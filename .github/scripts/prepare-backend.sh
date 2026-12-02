#!/usr/bin/env bash
# Menyusun isi /htdocs untuk backend InfinityFree dari checkout repo.
# Yang TIDAK disalin: .env (sudah ada di server) dan folder app/ (SPA, diurus workflow frontend).
set -euo pipefail

rm -rf stage-backend
mkdir -p stage-backend

# Front controller: arahkan ke folder app PHP yang diganti nama.
cp Backend/public/index.php stage-backend/index.php
sed -i "s#FCPATH . '../app/Config/Paths.php'#FCPATH . 'ci_app/Config/Paths.php'#" stage-backend/index.php

# .htaccess minimal: tanpa Options/IndexIgnore yang sering dilarang di shared hosting.
cat > stage-backend/.htaccess <<'HTACCESS'
# SIMPOS - konfigurasi Apache untuk InfinityFree.
DirectoryIndex index.php index.html

<IfModule mod_rewrite.c>
    RewriteEngine On
    RewriteBase /main/

    RewriteCond %{REQUEST_FILENAME} !-f
    RewriteCond %{REQUEST_FILENAME} !-d
    RewriteRule ^([\s\S]*)$ index.php/$1 [L,NC,QSA]
    RewriteCond %{HTTP:Authorization} .
    RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]
</IfModule>

<IfModule !mod_rewrite.c>
    ErrorDocument 404 index.php
</IfModule>

<FilesMatch "(^\.env.*$|^\.git.*$|^\.htaccess$|^\.htpasswd$)">
    Require all denied
</FilesMatch>
HTACCESS

# Folder inti CodeIgniter.
cp -a Backend/app stage-backend/ci_app
cp -a Backend/system stage-backend/system
cp -a Backend/vendor stage-backend/vendor
cp -a Backend/writable stage-backend/writable

# Aset publik milik backend (bukan SPA).
mkdir -p stage-backend/assets
cp -a Backend/public/assets/. stage-backend/assets/
cp Backend/public/favicon* Backend/public/apple-touch-icon.png Backend/public/robots.txt stage-backend/ 2>/dev/null || true

# Foto produk hasil unggahan admin.
mkdir -p stage-backend/uploads
cp -a Backend/public/uploads/. stage-backend/uploads/ 2>/dev/null || true

# Kunci folder internal.
for d in ci_app system vendor writable; do
    cat > "stage-backend/$d/.htaccess" <<'DENY'
<IfModule mod_authz_core.c>
    Require all denied
</IfModule>
<IfModule !mod_authz_core.c>
    Order deny,allow
    Deny from all
</IfModule>
DENY
done
printf '<!doctype html><title>403</title>' > stage-backend/writable/index.html

echo "Siap: $(find stage-backend -type f | wc -l) berkas"
