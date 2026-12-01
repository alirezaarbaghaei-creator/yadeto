#!/usr/bin/env bash
set -euo pipefail

# One-command setup for https://sound.yadeto.site/
# Run this inside your Python host directory (e.g. ~/sound.yadeto.site)

if [ ! -f "server.py" ]; then
  echo "Cloning mYb-studio/cilla-persian-tts..."
  git clone --depth 1 https://github.com/mYb-studio/cilla-persian-tts.git tmp_cilla
  cp -rn tmp_cilla/. .
  rm -rf tmp_cilla
fi

python3 -m pip install --upgrade pip
python3 -m pip install -r requirements.txt a2wsgi

echo ""
echo "Setup complete! You can now:"
echo "1) On cPanel/DirectAdmin Python App: set Application Startup File = passenger_wsgi.py, Entry point = application, then Restart."
echo "2) On VPS/Nginx: run 'uvicorn server:app --host 127.0.0.1 --port 8000' and proxy https://sound.yadeto.site/ -> http://127.0.0.1:8000"
