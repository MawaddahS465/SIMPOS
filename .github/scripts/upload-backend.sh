#!/usr/bin/env bash
# Unggah semua berkas stage-backend ke /htdocs hosting.
# Memakai curl --ftp-create-dirs agar folder yang belum ada dibuat otomatis.
# Tidak menghapus berkas di server (.env dan folder SPA tetap aman).
set -euo pipefail

cd stage-backend

find . -type f -print0 | xargs -0 -P 6 -I{} bash -c '
    file="$1"
    remote="/htdocs/main/${file#./}"
    curl --fail --silent --show-error \
        --ftp-create-dirs \
        --connect-timeout 20 \
        --max-time 120 \
        --retry 2 \
        --user "${FTP_USERNAME}:${FTP_PASSWORD}" \
        --upload-file "${file}" \
        "ftp://${FTP_SERVER}${remote}"
' _ {}
