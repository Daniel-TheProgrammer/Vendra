# Infrastructure

The servers' operating system and what the stack needs from it, as code.
What runs on them is deployed separately ([deployment](../docs/deployment.md)).

## A new server

1. A VPS with Ubuntu 24.04 LTS (2 vCPU, 4 GB RAM, 40 GB disk), reachable as
   `root` with your SSH key.
2. In `ansible/`, copy `inventory.example.yml` to `inventory.yml` (gitignored)
   and set the host's address. In `group_vars/all.yml` (or a
   `host_vars/<host>.yml`), set `admin_authorized_keys` (people) and
   `deploy_authorized_keys` (the environment's CI key; its private half is the
   `DEPLOY_SSH_KEY` secret).
3. Run it:

   ```sh
   cd infra/ansible
   ansible-galaxy collection install -r requirements.yml
   ansible-playbook site.yml -l staging -u root                 # the first time
   ansible-playbook site.yml -l staging -u ops --become         # every time after
   ```

   The first run turns root and password logins off. Check that
   `ssh ops@<host>` works before closing the root session.
4. `ssh-keyscan <host>` gives the `DEPLOY_KNOWN_HOSTS` secret.

## What the playbook does

| Role | |
| --- | --- |
| `base` | updates, UTC, the `ops` (sudo) and `deploy` (docker) accounts with key-only SSH, sshd hardening, fail2ban, unattended security updates (nightly reboot on staging, by hand on production), swap, kernel settings for Redis |
| `docker` | Docker Engine and the Compose plugin from Docker's repository; log rotation; `live-restore` so containers survive a daemon upgrade |
| `firewall` | ufw: deny inbound except SSH (rate limited), 80, 443 (TCP and UDP) |
| `app` | `/srv/vendra`, owned by the deploy user |

It is idempotent: change a role, run it again against every host.

Docker writes its own iptables rules for published ports, ahead of ufw. The
stack publishes only Caddy's 80 and 443, and Grafana on 127.0.0.1; keep it
that way (`deploy/compose.yaml`).
