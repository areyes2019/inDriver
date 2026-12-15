#!/usr/bin/env bash
# Cuenta, por día, cuántas personas abrieron el enlace de los anuncios: motopanda.mx/whatsapp o
# motopanda.mx/PideMotoPanda (los dos suman juntos). Lee el registro propio de esa regla en nginx, incluidos los días ya rotados (nginx guarda unos 14).
# No cuenta los robots que solo leen el enlace para armar la vista previa (Facebook, WhatsApp, etc.).
#
#   bash deploy/clics-pide-moto-panda.sh
set -euo pipefail
. "$(dirname "$0")/config.sh"

ssh "$SSH_ALIAS" "zcat -f /var/log/nginx/pide-moto-panda.log* 2>/dev/null" \
  | grep -viE 'facebookexternalhit|facebookcatalog|WhatsApp/|bot|crawler|spider|preview' \
  | awk '{ print substr($4, 2, 11) }' \
  | sort -t/ -k3,3n -k2,2M -k1,1n \
  | uniq -c \
  | awk 'BEGIN { total = 0; print "  Clics  Día" } { printf "  %5d  %s\n", $1, $2; total += $1 } END { printf "  -----\n  %5d  en total\n", total }'
