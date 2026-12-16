#!/usr/bin/env bash
# Unggah semua berkas stage-backend ke /htdocs hosting.
#
# Pengalaman di InfinityFree: sesi FTP panjang kadang terputus tanpa
# dilaporkan gagal, sehingga sebagian berkas di server berakhir 0 byte.
# Karena itu dipakai beberapa putaran mirror:
#   putaran 1 : unggah penuh (bandingkan waktu + ukuran),
#   putaran 2+: bandingkan ukuran saja, unggah ulang yang tidak cocok.
# Berhenti saat satu putaran tidak mengunggah apa pun. Daftar FTP per
# direktori (dipakai mirror) lebih lengkap daripada `find` rekursif.
# Tidak menghapus berkas di server (.env dan folder SPA tetap aman).
set -euo pipefail

cd stage-backend

open_cmd() {
    cat <<EOF
set ftp:ssl-allow no;
set net:max-retries 5;
set net:reconnect-interval-base 3;
set net:timeout 30;
open -u "${FTP_USERNAME}","${FTP_PASSWORD}" ${FTP_SERVER};
EOF
}

for round in 1 2 3 4; do
    log="/tmp/upload-${round}.log"
    mode=""
    if [ "${round}" -ge 2 ]; then
        mode="--ignore-time"
    fi

    set +e
    lftp -c "$(open_cmd)
    set mirror:parallel-transfer-count 2;
    mirror -R --no-perms --verbose=1 ${mode} . /htdocs;
    " 2>&1 | tee "${log}"
    rc=$?
    set -e

    n=$(grep -c "Transferring file" "${log}" || true)
    n=${n:-0}
    echo "== putaran ${round}: ${n} berkas diunggah (kode keluar ${rc}) =="

    if [ "${rc}" -eq 0 ] && [ "${n}" -eq 0 ]; then
        echo "Selesai: semua berkas cocok dengan server."
        exit 0
    fi
done

echo "GAGAL: berkas di server masih belum cocok setelah 4 putaran."
exit 1
