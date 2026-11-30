#!/usr/bin/env bash

# Installs the OpenLDAP server on a Debian or Ubuntu CI runner and lets its AppArmor profile reach the fixture directory.

set -euo pipefail

sudo env DEBIAN_FRONTEND=noninteractive apt-get update -q
sudo env DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends slapd

profile=/etc/apparmor.d/usr.sbin.slapd

if [[ -f "$profile" && -r /sys/module/apparmor/parameters/enabled ]] \
    && grep -qx Y /sys/module/apparmor/parameters/enabled \
    && grep -q 'local/usr.sbin.slapd' "$profile"; then
    sudo tee -a /etc/apparmor.d/local/usr.sbin.slapd >/dev/null <<'APPARMOR'
/tmp/yii2-ldap-fixture.*/ rw,
/tmp/yii2-ldap-fixture.*/** rwk,
APPARMOR
    sudo apparmor_parser -r "$profile"
fi
