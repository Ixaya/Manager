#!/bin/bash

# Path to php binary: $PHP_BIN, else the first php on PATH
php_bin=${PHP_BIN:-php}
# Path to website public folder: this script's parent project, /public
public_path="$(cd "$(dirname "$0")/.." && pwd)/public"
# Deprecated in most cases: ENVIRONMENT is handled via .env; only use when a custom env file (e.g. .env.dev) is required
# export CI_ENV=dev

# Force REQUEST_METHOD for CLI execution of REST controllers
method=GET
all_args=()

for arg in "$@"; do
  case "$arg" in
    --method=*)
      method="${arg#*=}"
      ;;
    *)
      all_args+=("$arg")
      ;;
  esac
done

export REQUEST_METHOD="$method"

# Replace this shell with nice + php (saves a process)
exec nice -n 10 "$php_bin" -f "$public_path/index.php" "${all_args[@]}"

