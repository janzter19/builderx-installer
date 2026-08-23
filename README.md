# BuilderX Web Installer

This repository is the sanitized, deployable contents of `/var/www/html/_installer`.

It contains:

- the BuilderX browser installer application;
- the current verified `builderX_phase_manager_clean` template;
- the BuilderX companion download endpoint and packaged VSIX;
- the checksum-bound release archive and manifest for source revision `f42551573029cf11757f2ff57fa16ca810f6fe58`.

The repository intentionally excludes `config.local.php`, database credentials, sessions, generated projects, acceptance workspaces, historical template rollback copies, and obsolete release archives.

Clone this repository directly as `/var/www/html/_installer`, create the host-local protected `config.local.php` from `config.example.php`, and open `http://localhost/_installer/`. Never commit `config.local.php`.

The canonical BuilderX source remains at [janzter19/builderx-developer](https://github.com/janzter19/builderx-developer).
