"""Real standard capture endpoints with optional notice flag on/off/missing schema, mock provider only."""
from pathlib import Path
import subprocess,sys
root=Path(__file__).resolve().parent
for mode in ('--notice-enabled','--notice-disabled','--notice-missing'):
    subprocess.run([sys.executable,str(root/'paypal-capture-parity-http-test.py'),mode],check=True)
