<?php

return [

    // A `map` is only legal inside a listener block, and inventing one
    // would mean guessing an address and port — either a no-op or a
    // hijack of a port something else already owns.
    'ols_listener_missing' => 'OpenLiteSpeed hat keinen Listener ":listener", an den diese Anwendung angehängt werden könnte. Legen Sie zuerst einen in der Webserver-Konfiguration an.',

    'reload_failed' => 'Ihre Änderung wurde gespeichert und hat den Konfigurationstest bestanden, aber der Webserver wurde nicht neu geladen und verwendet noch die vorherigen Einstellungen. Starten Sie den Webserver unter „Dienste“ neu oder prüfen Sie sein Protokoll.',

    'config_refused' => 'Der Webserver hat diese Änderung nicht angenommen, daher wurde sie nicht vorgenommen. Eine Regel dieser oder einer anderen Website ist möglicherweise ungültig; „Testen“ unter „Webkonfiguration“ kann zeigen, wo.',

    'config_not_restored' => 'Der Webserver hat diese Änderung nicht angenommen, und seine vorherige Konfiguration konnte nicht wiederhergestellt werden. Die Websites laufen vorerst weiter wie bisher; prüfen Sie den Webserver unter „Dienste“, bevor Sie ihn neu starten.',

];
