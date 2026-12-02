#!/usr/bin/env bash
# Unggah semua berkas stage-backend ke /htdocs hosting.
# Memakai curl --ftp-create-dirs agar folder yang belum ada dibuat otomatis.
# Tidak menghapus berkas di server (.env dan folder SPA tetap aman).
set -euo pipefail

cd stage-backend

# InfinityFree membatasi koneksi FTP bersamaan; 2 worker + retry lebih aman.
find . -type f -print0 | xargs -0 -P 2 -I{} bash -c '
    file="$1"
    remote="/htdocs/main/${file#./}"
    curl --fail --silent --show-error \
        --ftp-create-dirs \
        --connect-timeout 30 \
        --max-time 180 \
        --retry 5 \
        --retry-delay 2 \
        --user "${FTP_USERNAME}:${FTP_PASSWORD}" \
        --upload-file "${file}" \
        "ftp://${FTP_SERVER}${remote}"
' _ {}
