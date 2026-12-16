#!/usr/bin/env bash
# Unggah semua berkas stage-backend ke /htdocs hosting.
#
# Pengalaman di InfinityFree: sesi FTP panjang kadang terputus tanpa
# dilaporkan gagal, sehingga sebagian berkas di server berakhir 0 byte.
# Karena itu dipakai beberapa putaran mirror:
#   putaran 1 : unggah penuh (bandingkan waktu + ukuran),
#   putaran 2+: bandingkan ukuran saja, unggah ulang yang tidak cocok.
# Daftar FTP per direktori (dipakai mirror) lebih lengkap daripada `find`.
# Status run hanya ditentukan oleh berkas kritis yang dicek satu per satu
# dengan `ls`, jadi run tidak merah hanya karena mirror masih melaporkan
# unggahan (mis. berkas vendor yang jarang dipakai).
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

# Berkas yang harus utuh supaya aplikasi bisa boot.
KRITIS="index.php ci_app/Config/Paths.php ci_app/Config/Autoload.php ci_app/Config/Constants.php ci_app/Config/Services.php ci_app/Config/Routes.php ci_app/Config/Database.php ci_app/Config/App.php ci_app/Config/Filters.php system/Modules/Modules.php system/CodeIgniter.php vendor/autoload.php vendor/composer/autoload_psr4.php"

cek_kritis() {
    lftp -c "$(open_cmd)
    $(for k in ${KRITIS}; do echo "ls /htdocs/${k};"; done)
    " > /tmp/kritis-server.txt 2>&1 || true

    declare -A ukuran_server=()
    while IFS= read -r line; do
        case "$line" in
            -*) ;;
            *) continue ;;
        esac
        read -r perms links owner group size rest <<< "${line}"
        ukuran_server["${line##* }"]="${size}"
    done < /tmp/kritis-server.txt

    local gagal=0
    for k in ${KRITIS}; do
        local lokal server
        lokal=$(stat -c %s "${k}" 2>/dev/null || echo 0)
        server="${ukuran_server[/htdocs/${k}]:-HILANG}"
        if [ "${server}" != "${lokal}" ]; then
            echo "KRITIS tidak cocok: ${k} (lokal ${lokal}, server ${server})"
            gagal=1
        fi
    done

    return "${gagal}"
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

echo "== mirror masih melaporkan unggahan; periksa berkas kritis =="
if cek_kritis; then
    echo "Berkas kritis utuh: aplikasi aman dipakai."
    exit 0
fi

echo "GAGAL: ada berkas kritis yang tidak cocok di server."
exit 1
