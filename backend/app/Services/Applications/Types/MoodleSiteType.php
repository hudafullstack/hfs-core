<?php

namespace App\Services\Applications\Types;

use App\Models\Application;
use App\Services\Server\Applications\Installers\MoodleInstaller;

/**
 * Moodle — learning management system.
 */
class MoodleSiteType extends AbstractSiteType
{
    public function name(): string
    {
        return 'moodle';
    }

    public function method(): string
    {
        return 'one_click';
    }

    public function servingProfile(): string
    {
        return 'php';
    }

    public function category(): string
    {
        return 'education';
    }

    public function icon(): string
    {
        return 'graduation-cap';
    }

    public function popular(): bool
    {
        return false;
    }

    public function needsDatabase(): bool
    {
        return true;
    }

    public function fields(): array
    {
        return array_merge($this->commonFields(), [
            $this->field('site_name', 'text', required: true, extra: ['placeholder' => __('application.placeholders.site_name')]),
            $this->field('short_name', 'text', required: true, extra: ['placeholder' => __('application.placeholders.short_name')]),
            $this->field('admin_user', 'text', required: true, extra: ['default' => 'admin']),
            $this->field('admin_email', 'email', required: true, extra: ['placeholder' => __('application.placeholders.admin_email')]),
            $this->field('admin_password', 'password', required: true, extra: ['generate' => true]),
            $this->field('table_prefix', 'text', advanced: true, extra: ['default' => 'mdl_']),
        ], $this->phpFields());
    }

    public function rules(): array
    {
        return [
            'site_name' => ['required', 'string', 'max:255'],
            'short_name' => ['required', 'string', 'max:255'],
            'admin_user' => ['required', 'string', 'max:100', 'regex:/^[a-z0-9._@-]+$/'],
            'admin_email' => ['required', 'email', 'max:255'],
            // Moodle's default policy, enforced here rather than waived at
            // install time: waiving it would admit a weak password, and a
            // failed reset would strand the account on a random one.
            'admin_password' => [
                'required', 'string', 'min:8',
                'regex:/[a-z]/', 'regex:/[A-Z]/', 'regex:/[0-9]/', 'regex:/[^A-Za-z0-9]/',
            ],
            'table_prefix' => ['nullable', 'string', 'max:10', 'regex:/^[a-z0-9_]+$/'],
        ];
    }

    /**
     * Moodle 5.2 and 5.3, the lines {@see MoodleInstaller} chooses between: both require PHP 8.3
     * in their `admin/environment.xml` and state no ceiling, hence null.
     */
    public function supportedPhpRange(): ?array
    {
        return ['min' => '8.3', 'max' => null];
    }

    /** A site from before 5.1 (no `public/` folder) is on 5.0, which runs on PHP 8.2 too. */
    public function supportedPhpRangeFor(Application $application): ?array
    {
        return $this->hasCodeAboveWebRoot($application)
            ? $this->supportedPhpRange()
            : ['min' => '8.2', 'max' => null];
    }

    /**
     * Since 5.1 Moodle is served from `public/`; `config.php`, `admin/cli` and the rest of the
     * code stay one level above it.
     */
    public function defaultWebRoot(): string
    {
        return '/public';
    }

    /** Served from the folder above, Moodle answers every page with an error. */
    public function fixedWebRoot(): ?string
    {
        return $this->defaultWebRoot();
    }

    /** Not a site from before 5.1: it is served from another folder and has all its code there. */
    public function hasCodeAboveWebRoot(Application $application): bool
    {
        return trim((string) $application->web_root, '/') === trim($this->defaultWebRoot(), '/');
    }
}
