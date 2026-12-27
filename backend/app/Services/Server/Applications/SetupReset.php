<?php

namespace App\Services\Server\Applications;

use App\Actions\Server\Database\DeleteDatabase;
use App\Enums\ApplicationStatus;
use App\Exceptions\Server\Application\ProvisioningFailedException;
use App\Exceptions\Server\ServerOperationException;
use App\Models\Application;
use App\Models\Database;
use App\Models\SystemUser;
use App\Services\Server\ServerOps;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Lets a broken first setup start from nothing.
 *
 * An installer stopped halfway leaves tables behind, and most applications refuse to install into a
 * database that is not empty, so a retry failed for ever.
 *
 * 🔴 It deletes data, so it only ever touches a site whose setup never finished:
 *  - `unfinished_setup` is set when the panel creates a one-click site and cleared the moment the site
 *    is active ({@see Application::booted()}). Null, also for every site from before the column: hands off.
 *  - an application whose own installer finished is kept too. Its steps say so, and the next attempt clears
 *    `unfinished_setup` for good before it forgets them ({@see ProvisionProgress::open()}).
 *  - a container site (`docker`) is never touched: its data is in volumes and in files the owner edits.
 *  - a setup that never got to its first step has nothing to delete.
 *  - only the database this setup created is deleted, never one somebody attached to the site.
 */
class SetupReset
{
    /** Folders an installer makes beside `public_html`. */
    private const FOLDERS = ['moodle' => ['moodledata']];

    public function __construct(
        private InstallerManager $installers,
        private DeleteDatabase $deleteDatabase,
        private ServerOps $serverOps,
    ) {}

    public function allowed(Application $application): bool
    {
        return $application->unfinished_setup !== null
            && $this->status($application) !== ApplicationStatus::Active
            && $application->serving_profile !== 'docker'
            && $this->installers->hasInstaller((string) $application->site_type)
            && (array) $application->steps !== []
            && ! in_array('install_app', (array) $application->steps, true);
    }

    /**
     * What "Retry setup" would delete, so it can be asked for first. Null when it deletes nothing.
     *
     * @return list<string>|null
     */
    public function deletes(Application $application): ?array
    {
        if ($this->status($application) !== ApplicationStatus::Failed || ! $this->allowed($application)) {
            return null;
        }

        return $this->databaseId($application) === null ? ['files'] : ['files', 'database'];
    }

    private function status(Application $application): ?ApplicationStatus
    {
        /** @var ApplicationStatus|null $status The model casts this column to the enum. */
        $status = $application->status;

        return $status;
    }

    /** The database this setup created, if it got that far. */
    private function databaseId(Application $application): ?int
    {
        /** @var array{database_id?: int}|null $setup The model casts this column to an array. */
        $setup = $application->unfinished_setup;

        return $setup['database_id'] ?? null;
    }

    /**
     * @throws ProvisioningFailedException the database could not be deleted; nothing else was touched
     */
    public function run(Application $application): void
    {
        if (! $this->allowed($application)) {
            return;
        }

        $this->deleteDatabase($application);

        foreach (['public_html', ...self::FOLDERS[$application->site_type] ?? []] as $folder) {
            $this->emptyFolder($application, $application->rootPath().'/'.$folder);
        }
    }

    private function deleteDatabase(Application $application): void
    {
        $database = Database::query()
            ->whereKey($this->databaseId($application) ?? 0)
            ->where('application_id', $application->id)
            ->first();

        if ($database === null) {
            return;
        }

        try {
            $this->deleteDatabase->execute($database);
        } catch (Throwable $e) {
            if ($e instanceof ServerOperationException) {
                throw new ProvisioningFailedException('create_database', $e->reference);
            }

            $reference = (string) Str::uuid();
            Log::channel('server-ops')->error('the database of a broken setup could not be deleted', [
                'application' => $application->id, 'database' => $database->name, 'exception' => $e::class,
                'message' => $e->getMessage(), 'reference' => $reference,
            ]);

            throw new ProvisioningFailedException('create_database', $reference);
        }

        $application->forceFill(['unfinished_setup' => []])->save();
        $application->unsetRelation('databases');
    }

    /**
     * As the site's own user, and `find -delete` never follows a link, so it reaches nothing that
     * user could not delete. What is left is no reason to stop: the installer writes over it.
     */
    private function emptyFolder(Application $application, string $path): void
    {
        /** @var SystemUser|null $owner */
        $owner = $application->systemUser;
        $user = $owner?->username;

        if ($user === null) {
            return;
        }

        $context = ['feature' => 'application', 'op' => 'reset_failed_setup', 'application' => $application->id];

        if ($this->serverOps->probe(['runuser', '-u', $user, '--', 'test', '-d', $path], $context)->ok) {
            $this->serverOps->run(['runuser', '-u', $user, '--', 'find', $path, '-mindepth', '1', '-delete'], $context);
        }
    }
}
