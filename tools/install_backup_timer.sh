#!/bin/sh
set -eu

DEST=$(CDPATH='' cd -- "${1:-$(dirname -- "$0")/..}" && pwd)

cat > /etc/systemd/system/submw-backup.service <<EOF
[Unit]
Description=Subscription Middleware backup worker
After=network-online.target
Wants=network-online.target

[Service]
Type=oneshot
User=www-data
Group=www-data
WorkingDirectory="${DEST}"
ExecStart=/usr/bin/php "${DEST}/tools/backup_worker.php"
NoNewPrivileges=true
PrivateTmp=true
EOF

cat > /etc/systemd/system/submw-backup.timer <<'EOF'
[Unit]
Description=Check the Subscription Middleware backup schedule

[Timer]
OnBootSec=30s
OnUnitInactiveSec=30s
AccuracySec=1s

[Install]
WantedBy=timers.target
EOF

systemctl daemon-reload
systemctl enable --now submw-backup.timer
