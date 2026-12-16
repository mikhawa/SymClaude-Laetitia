#!/bin/sh
# Contrôle de syntaxe et test des modules JS purs de la mesure d'audience (aucun Node dans le conteneur php : image jetable).
# Les modules sont copiés en .mjs dans un dossier temporaire (assets/ n'a pas de package.json "type: module").
# Usage, depuis la racine du dépôt : sh tests/Js/lancer.sh
set -eu
racine=$(cd "$(dirname "$0")/../.." && pwd)
tmp=$(mktemp -d)
mkdir -p "$tmp/assets/mesure" "$tmp/tests/Js"
for f in nettoyage consentement matomo demarrage; do
    sed "s#from './\([a-z]*\)\.js'#from './\1.mjs'#" "$racine/assets/mesure/$f.js" > "$tmp/assets/mesure/$f.mjs"
done
cp "$racine/tests/Js/mesure.test.mjs" "$tmp/tests/Js/"
docker run --rm -v "$tmp":/w:ro -w /w node:22-alpine sh -c '
    for f in assets/mesure/*.mjs; do node --check "$f"; done
    node tests/Js/mesure.test.mjs'
rm -rf "$tmp"
