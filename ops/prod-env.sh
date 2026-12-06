#!/usr/bin/env bash
# Cambia variables del .env de producción del backend y hace que la app las tome.
#
#   ops/prod-env.sh set AI_QUALIFIER_PILOT_TENANTS=41 AI_QUALIFIER_DAILY_CAP=6
#   ops/prod-env.sh unset AI_QUALIFIER_DAILY_CAP
#
# Corre desde tu máquina y edita el .env del VPS por SSH; antes guarda un
# backup. Las variables del frontend (NEXT_PUBLIC_*) se meten en el build:
# no se pueden cambiar así.
set -euo pipefail

PROD_HOST=${SI_PROD_HOST:-root@72.62.12.121}
BACKEND_DIR=/opt/apps/si-crm/crm-si-back
KEPT_BACKUPS=10

main() {
  local command=${1:-}
  shift || true

  case $command in
    set) set_vars "$@" ;;
    unset) unset_vars "$@" ;;
    *) usage ;;
  esac
}

usage() {
  echo "Uso: $0 set CLAVE=valor [CLAVE=valor ...]" >&2
  echo "     $0 unset CLAVE [CLAVE ...]" >&2
  exit 1
}

set_vars() {
  (($#)) || usage
  local pair
  for pair in "$@"; do validate_pair "$pair"; done

  confirm_production cargar "${@%%=*}"
  run_remote set "$@"
}

unset_vars() {
  (($#)) || usage
  local key
  for key in "$@"; do validate_key "$key"; done

  confirm_production borrar "$@"
  run_remote unset "$@"
}

validate_key() {
  [[ $1 =~ ^[A-Z][A-Z0-9_]*$ ]] || fail "Nombre de variable inválido: $1"
}

# Comillas simples y saltos de línea romperían el formato del .env.
validate_pair() {
  [[ $1 == *=* ]] || fail "Falta el valor: $1 (usá CLAVE=valor)"
  validate_key "${1%%=*}"
  [[ $1 != *"'"* && $1 != *$'\n'* ]] || fail "${1%%=*}: el valor no puede tener comillas simples ni saltos de línea"
}

confirm_production() {
  local action=$1
  shift
  echo "Variables a $action en $PROD_HOST: $*"
  local answer
  read -rp "¿Aplicar en producción? [s/N] " answer
  [[ $answer == s ]] || exit 0
}

# Los argumentos viajan en base64 para que SSH no reinterprete comillas ni espacios.
run_remote() {
  local mode=$1
  shift
  local args=() arg
  for arg in "$@"; do args+=("$(printf %s "$arg" | base64 | tr -d '\n')"); done

  ssh "$PROD_HOST" bash -s -- "$BACKEND_DIR" "$KEPT_BACKUPS" "$mode" "${args[@]}" \
    < <(declare -f remote_main backup_env write_var quote_value; echo 'remote_main "$@"')
}

fail() {
  echo "$1" >&2
  exit 1
}

# --- Lo que sigue corre en el VPS ---

remote_main() {
  set -euo pipefail
  local dir=$1 kept=$2 mode=$3
  shift 3
  cd "$dir"

  backup_env "$kept"
  local encoded
  for encoded in "$@"; do
    write_var "$mode" "$(printf %s "$encoded" | base64 -d)"
  done
  # Con secretos adentro, solo root lo lee.
  chmod 600 .env

  bash scripts/reload-config.sh
}

backup_env() {
  local kept=$1 backup
  # El PID evita que dos cambios en el mismo segundo pisen el mismo backup.
  backup=.env.bak-$(date +%Y%m%d-%H%M%S)-$$
  cp .env "$backup"
  # Nombres generados acá: sin espacios ni caracteres raros, ls alcanza.
  # shellcheck disable=SC2012
  ls -1t .env.bak-* | tail -n +$((kept + 1)) | xargs -r rm --
  echo "Backup: $PWD/$backup"
}

# set: reemplaza la línea de la variable o la agrega al final. unset: la borra.
write_var() {
  local mode=$1 entry=$2
  local key=${entry%%=*} line=""
  [[ $mode == set ]] && line="$key=$(quote_value "${entry#*=}")"

  KEY=$key LINE=$line awk '
    BEGIN { found = 0 }
    index($0, ENVIRON["KEY"] "=") == 1 { found = 1; if (ENVIRON["LINE"] != "") print ENVIRON["LINE"]; next }
    { print }
    END { if (!found && ENVIRON["LINE"] != "") print ENVIRON["LINE"] }
  ' .env > .env.next
  mv .env.next .env
  echo "  $mode: $key"
}

# Comillas simples solo si hace falta: Laravel y docker compose las leen como literal.
quote_value() {
  if [[ $1 =~ ^[A-Za-z0-9_./:@,*+-]*$ ]]; then
    printf %s "$1"
  else
    printf "'%s'" "$1"
  fi
}

if [[ ${BASH_SOURCE[0]} == "$0" ]]; then
  main "$@"
fi
