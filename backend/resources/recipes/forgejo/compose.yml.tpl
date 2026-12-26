{{-- Managed by the panel. Manual edits are overwritten on the next deploy.
     Forgejo: generated from the golden fixture by template-from-golden.php. --}}
name: {{ project }}

services:
  app:
    image: {{ image.app }}
    restart: unless-stopped
    mem_limit: {{ memory_limit }}
{{#if cpu_limit}}
    cpus: {{ cpu_limit }}
{{/if}}
    logging:
      driver: json-file
      options:
        max-size: "10m"
        max-file: "3"

    {{-- --}}
    ports:
      - "127.0.0.1:{{ app_port }}:{{ container_port }}"

    environment:
      FORGEJO__server__ROOT_URL: "{{ url }}"
      FORGEJO__security__REVERSE_PROXY_TRUSTED_PROXIES: "127.0.0.0/8,::1/128,172.16.0.0/12,192.168.0.0/16"

    volumes:
      - {{ volume.data }}:/data


volumes:
  {{ volume.data }}:
    external: true
