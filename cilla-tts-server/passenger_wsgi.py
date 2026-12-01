import os
import sys
from pathlib import Path

CURRENT_DIR = Path(__file__).parent.resolve()
if str(CURRENT_DIR) not in sys.path:
    sys.path.insert(0, str(CURRENT_DIR))

from a2wsgi import ASGIMiddleware
from server import app as fastapi_app

# Phusion Passenger (cPanel / DirectAdmin Python App) entrypoint
application = ASGIMiddleware(fastapi_app)
