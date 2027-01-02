The interface of the panel, built from the frontend/ folder of the release.

Servers install it instead of building it themselves: frontend/scripts/finished-interface.mjs.
Unpack it: node -e 'process.stdin.pipe(zlib.createBrotliDecompress()).pipe(process.stdout)' < interface.tar.br | tar -t
