#!/usr/bin/env bash
# El README declara la versión y el PHP de la cabecera del plugin (gateway#34).
set -euo pipefail
cd "$(dirname "$0")/.."

cabecera_version=$(sed -n 's/^ \* Version: //p' convoca-gateway.php | head -1 | tr -d '[:space:]')
cabecera_php=$(sed -n 's/^ \* Requires PHP: //p' convoca-gateway.php | head -1 | tr -d '[:space:]')
readme_version=$(awk '/^## Version$/{encontrado=1; next} encontrado && NF {gsub(/[[:space:]]/, ""); print; exit}' README.md)
readme_phps=$(grep -oE 'PHP [0-9]+\.[0-9]+\+' README.md | sort -u || true)
cabecera_tested=$(sed -n 's/^ \* Tested up to: //p' convoca-gateway.php | head -1 | tr -d '[:space:]')
readme_tested=$(sed -n 's/^Tested up to: //p' readme.txt | head -1 | tr -d '[:space:]')

[ -n "$cabecera_version" ] && [ -n "$cabecera_php" ] || { echo "Falta Version o Requires PHP en la cabecera"; exit 1; }
[ "$cabecera_version" = "$readme_version" ] || { echo "README versión '$readme_version' != cabecera '$cabecera_version'"; exit 1; }
[ "$readme_phps" = "PHP ${cabecera_php}+" ] || { echo "README PHP '$readme_phps' != cabecera 'PHP ${cabecera_php}+'"; exit 1; }
# «Tested up to» no puede dar dos cifras (gateway#101).
[ -n "$cabecera_tested" ] && [ "$cabecera_tested" = "$readme_tested" ] || { echo "Tested up to cabecera '$cabecera_tested' != readme.txt '$readme_tested'"; exit 1; }

echo "README coherente: $cabecera_version, PHP $cabecera_php, Tested up to $cabecera_tested"
