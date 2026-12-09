#!/bin/sh
# Create short-lived certificates for the isolated test database and its client.
# Parameter 1: test-owned output directory, mounted only into the package test services.
# Returns zero on success; missing arguments or an OpenSSL failure stop the test service.
# Files are readable by MySQL's service user. These keys protect no application data.
set -eu
umask 022
cert_directory=${1:?Supply the isolated certificate directory}
mkdir -p "$cert_directory"
extension_config=/app/tests/Fixtures/mysql-tls/openssl.cnf
# Repeated compose runs must keep the CA already loaded by the running test server.
if [ -f "$cert_directory/.ready" ]; then
    if ! openssl x509 -in "$cert_directory/ca-cert.pem" -checkend 3600 -noout >/dev/null 2>&1; then
        echo 'Test TLS certificates expired. Run docker compose down --volumes, then retry.' >&2
        exit 1
    fi
    exit 0
fi

openssl req -x509 -newkey rsa:2048 -nodes -days 2 -sha256 \
    -subj '/CN=CommonORM test CA' -config "$extension_config" -extensions ca \
    -keyout "$cert_directory/ca-key.pem" -out "$cert_directory/ca-cert.pem" >/dev/null 2>&1
for certificate_name in server client; do
    openssl req -newkey rsa:2048 -nodes -sha256 -subj "/CN=$certificate_name" \
        -config "$extension_config" -keyout "$cert_directory/$certificate_name-key.pem" \
        -out "$cert_directory/$certificate_name.csr" >/dev/null 2>&1
    openssl x509 -req -days 2 -sha256 -in "$cert_directory/$certificate_name.csr" \
        -CA "$cert_directory/ca-cert.pem" -CAkey "$cert_directory/ca-key.pem" -CAcreateserial \
        -extfile "$extension_config" -extensions "$certificate_name" \
        -out "$cert_directory/$certificate_name-cert.pem" >/dev/null 2>&1
    rm "$cert_directory/$certificate_name.csr"
done
chmod 644 "$cert_directory/server-key.pem"
touch "$cert_directory/.ready"
