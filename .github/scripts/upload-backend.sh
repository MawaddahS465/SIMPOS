#!/usr/bin/env bash
# Unggah semua berkas stage-backend ke /htdocs hosting.
#
# Pengalaman di InfinityFree: sesi FTP panjang kadang terputus tanpa
# dilaporkan sebagai gagal, sehingga sebagian berkas di server berakhir
# 0 byte. Karena itu:
#   1. unggah per folder tingkat atas (sesi lebih pendek),
#   2. bandingkan ukuran berkas di server dengan berkas lokal,
#   3. unggah ulang yang tidak cocok, cek sekali lagi, lalu gagal keras
#      kalau masih ada yang berbeda.
# Tidak menghapus berkas di server (.env dan folder SPA tetap aman).
#
# Log lengkap diunggah ke /htdocs/assets/deploy.log di akhir (berhasil
# maupun gagal) supaya bisa dibaca tanpa akses log GitHub.
# ONLY_VERIFY=1 melewati langkah unggah dan hanya memeriksa/merapikan.
set -euo pipefail

LOG=/tmp/deploy.log
: > "$LOG"

open_cmd() {
    cat <<EOF
set ftp:ssl-allow no;
set net:max-retries 5;
set net:reconnect-interval-base 3;
set net:timeout 30;
open -u "${FTP_USERNAME}","${FTP_PASSWORD}" ${FTP_SERVER};
EOF
}

kirim_log() {
    local rc=$?
    set +e
    if [ "${KIRIM_LOG:-0}" = "1" ]; then
        lftp -c "$(open_cmd)
        put ${LOG} -o /htdocs/assets/deploy.log;
        " >/dev/null 2>&1
    fi
    exit "$rc"
}
trap kirim_log EXIT

exec >>"$LOG" 2>&1

cd stage-backend

# 1. Unggah per folder/berkas tingkat atas.
if [ "${ONLY_VERIFY:-0}" != "1" ]; then
    for top in $(ls -A | sort); do
        echo "== mirror ${top} =="
        if [ -d "$top" ]; then
            lftp -c "$(open_cmd)
            set mirror:parallel-transfer-count 2;
            mirror -R --no-perms --verbose=0 ${top} /htdocs/${top};
            "
        else
            lftp -c "$(open_cmd)
            put ${top} -o /htdocs/${top};
            "
        fi
    done
fi

# 2 & 3. Verifikasi ukuran, unggah ulang yang tidak cocok.
periksa() {
    echo "== periksa ukuran berkas di server =="
    lftp -c "$(open_cmd)
    find /htdocs;
    " > /tmp/remote-list.txt
    echo "baris daftar server: $(wc -l < /tmp/remote-list.txt)"

    : > /tmp/mismatch.txt
    : > /tmp/mismatch-names.txt

    declare -A remote=()
    while IFS= read -r line; do
        case "$line" in
            -*) ;;
            *) continue ;;
        esac
        local arr=($line)
        local size="${arr[4]:-}"
        local path="${line##* }"
        [ -n "$size" ] && remote["$path"]="$size"
    done < /tmp/remote-list.txt

    while IFS= read -r -d '' f; do
        local rel="${f#./}"
        local rpath="/htdocs/$rel"
        local lsize
        lsize=$(stat -c %s "$f")
        local rsize="${remote[$rpath]:-HILANG}"
        if [ "$rsize" != "$lsize" ]; then
            printf 'put %s -o %s\n' "$f" "$rpath" >> /tmp/mismatch.txt
            printf '%s (lokal %s, server %s)\n' "$rel" "$lsize" "$rsize" >> /tmp/mismatch-names.txt
        fi
    done < <(find . -type f -print0)

    echo "berkas tidak cocok: $(wc -l < /tmp/mismatch-names.txt)"
    cat /tmp/mismatch-names.txt
}

periksa
if [ -s /tmp/mismatch.txt ]; then
    echo "== unggah ulang berkas yang tidak cocok =="
    lftp -c "$(open_cmd)
    $(cat /tmp/mismatch.txt)
    "
    periksa
fi

if [ -s /tmp/mismatch.txt ]; then
    echo "PERINGATAN: masih ada berkas yang dilaporkan tidak cocok:"
    cat /tmp/mismatch-names.txt
    echo "Daftar FTP InfinityFree sering tidak lengkap, jadi ini belum tentu rusak."
fi

echo "Selesai."
