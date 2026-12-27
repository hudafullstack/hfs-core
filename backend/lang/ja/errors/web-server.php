<?php

return [

    // A `map` is only legal inside a listener block, and inventing one
    // would mean guessing an address and port — either a no-op or a
    // hijack of a port something else already owns.
    'ols_listener_missing' => 'OpenLiteSpeed にこのアプリケーションを紐づける ":listener" リスナーがありません。先に Web サーバー設定で追加してください。',

    'reload_failed' => '変更は保存され、設定テストにも合格しましたが、Web サーバーが再読み込みされなかったため、以前の設定のまま動作しています。「サービス」から Web サーバーを再起動するか、ログを確認してください。',

    'config_refused' => 'Web サーバーがこの変更を受け付けなかったため、何も変更されていません。ルールファイルの誤りが原因の可能性があります（別のサイトのファイルの場合もあります）。「Web 設定」の「テスト」でファイルと行を確認できます。',

];
