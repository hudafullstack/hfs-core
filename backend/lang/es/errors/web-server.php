<?php

return [

    // A `map` is only legal inside a listener block, and inventing one
    // would mean guessing an address and port — either a no-op or a
    // hijack of a port something else already owns.
    'ols_listener_missing' => 'OpenLiteSpeed no tiene un listener ":listener" al que asociar esta aplicación. Añade uno en la configuración del servidor web primero.',

    'reload_failed' => 'El cambio se guardó y superó la prueba de configuración, pero el servidor web no se recargó y sigue usando la configuración anterior. Reinicia el servidor web desde Servicios o revisa su registro.',

    'config_refused' => 'El servidor web no aceptó este cambio, así que no se cambió nada. El motivo puede ser un error en un archivo de reglas, también en el de otro sitio. «Probar» en Configuración web indica el archivo y la línea.',

];
