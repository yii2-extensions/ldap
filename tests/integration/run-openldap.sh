#!/usr/bin/env bash

set -euo pipefail

root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../.." && pwd)"
schema="${LDAP_SCHEMA_DIR:-/etc/ldap/schema}"
slapd="${SLAPD_BIN:-slapd}"
slapadd="${SLAPADD_BIN:-slapadd}"
php_bin="${PHP_BIN:-php}"
port_a="${LDAP_TEST_PORT_A:-13891}"
port_b="${LDAP_TEST_PORT_B:-13892}"
work="$(mktemp -d /tmp/yii2-ldap-fixture.XXXXXXXX)"
pids=()

cleanup() {
    if (("${#pids[@]}" > 0)); then
        kill "${pids[@]}" 2>/dev/null || true
        wait "${pids[@]}" 2>/dev/null || true
    fi
    rm -rf -- "$work"
}

trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

# Disposable credentials, database, and CA. Neither listener is reachable from the LAN.
ulimit -n 1024
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj '/CN=Yii2 LDAP fixture CA' \
    -keyout "$work/ca.key" -out "$work/ca.pem" >"$work/openssl.log" 2>&1
openssl req -newkey rsa:2048 -nodes -subj '/CN=localhost' -keyout "$work/host.key" \
    -out "$work/host.csr" >>"$work/openssl.log" 2>&1
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj '/CN=Untrusted fixture CA' \
    -keyout "$work/untrusted.key" -out "$work/untrusted.pem" >>"$work/openssl.log" 2>&1
printf 'subjectAltName=DNS:localhost,IP:127.0.0.1\nextendedKeyUsage=serverAuth\n' >"$work/host.ext"
openssl x509 -req -in "$work/host.csr" -CA "$work/ca.pem" -CAkey "$work/ca.key" -CAcreateserial \
    -days 1 -extfile "$work/host.ext" -out "$work/host.pem" >>"$work/openssl.log" 2>&1

start_directory() {
    local name="$1" port="$2" team="$3" base="dc=$1,dc=test"
    mkdir "$work/$name"
    {
        if [[ -n "${LDAP_MODULE_DIR:-}" ]]; then
            printf 'modulepath %s\nmoduleload back_mdb\n' "$LDAP_MODULE_DIR"
        fi
        cat <<EOF
include $schema/core.schema
include $schema/cosine.schema
include $schema/inetorgperson.schema
pidfile $work/$name.pid
argsfile $work/$name.args
TLSCertificateFile $work/host.pem
TLSCertificateKeyFile $work/host.key
TLSCACertificateFile $work/ca.pem
threads 2
database mdb
maxsize 10485760
suffix "$base"
rootdn "cn=fixture,$base"
rootpw fixture-admin
directory $work/$name
access to attrs=userPassword
    by anonymous auth
    by self auth
    by * none
access to attrs=uniqueMember
    by dn.exact="cn=writer,$base" write
    by dn.exact="cn=reader,$base" read
    by * none
access to *
    by dn.exact="cn=writer,$base" read
    by dn.exact="cn=reader,$base" read
    by * none
EOF
    } >"$work/$name.conf"

    cat >"$work/$name.ldif" <<EOF
dn: $base
objectClass: top
objectClass: dcObject
objectClass: organization
dc: $name
o: LDAP fixture

dn: cn=reader,$base
objectClass: organizationalRole
objectClass: simpleSecurityObject
cn: reader
userPassword: read&amp;fixture

dn: cn=writer,$base
objectClass: organizationalRole
objectClass: simpleSecurityObject
cn: writer
userPassword: write&amp;fixture

dn: uid=alex,$base
objectClass: inetOrgPerson
uid: alex
cn: Alex $name
sn: Test
mail: alex@$name.test
userPassword: user&amp;fixture

dn: uid=chris,$base
objectClass: inetOrgPerson
uid: chris
cn: Chris $name
sn: Test

dn: cn=$team,$base
objectClass: groupOfUniqueNames
cn: $team
uniqueMember: uid=alex,$base
EOF

    "$slapadd" -f "$work/$name.conf" -l "$work/$name.ldif"
    "$slapd" -f "$work/$name.conf" -h "ldap://127.0.0.1:$port" -d 0 >"$work/$name.log" 2>&1 &
    pids+=("$!")
}

start_directory first "$port_a" operators
start_directory second "$port_b" auditors

for port in "$port_a" "$port_b"; do
    ready=false
    for _ in {1..50}; do
        if (echo >/dev/tcp/127.0.0.1/"$port") 2>/dev/null; then
            ready=true
            break
        fi
        sleep 0.1
    done
    if [[ "$ready" != true ]]; then
        cat "$work/first.log" "$work/second.log" >&2
        exit 1
    fi
done

coverage=()
if [[ "${LDAP_COVERAGE:-0}" == 1 ]]; then
    coverage+=(--coverage-text)
fi

LDAPTLS_CACERT="$work/ca.pem" LDAPTLS_REQCERT=never LDAP_TEST_PORT_A="$port_a" LDAP_TEST_PORT_B="$port_b" \
    "$php_bin" "$root/vendor/bin/phpunit" "${coverage[@]}" --filter 'testLoginNative|testIncompletePaged|testMissingResponseControl|testRejectedService' "$root/tests/integration/OpenLdapScenario.php"
LDAPTLS_CACERT="$work/untrusted.pem" LDAPTLS_REQCERT=never LDAP_TEST_PORT_A="$port_a" \
    "$php_bin" "$root/vendor/bin/phpunit" "${coverage[@]}" --filter 'testRejectsUntrusted' "$root/tests/integration/OpenLdapScenario.php"
