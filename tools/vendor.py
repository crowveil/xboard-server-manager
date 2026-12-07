"""Verify the existing isolated SSH distribution without modifying it."""

import argparse
import json
from pathlib import Path
import re
import shutil
import subprocess
import tempfile

ROOT = Path(__file__).resolve().parents[1] / "ServerManager"


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--php", default="php", help="PHP 8.2+ executable")
    args = parser.parse_args()
    versions = json.loads((ROOT / "vendor/versions.json").read_text())
    for key in ("phpseclib/phpseclib", "paragonie/constant_time_encoding"):
        record = versions[key]
        if not re.fullmatch(r"v?\d+\.\d+\.\d+", record["version"]) or not re.fullmatch(
            r"[0-9a-f]{40}", record["reference"]
        ):
            raise ValueError(f"Invalid vendor provenance for {key}")
    with tempfile.TemporaryDirectory(prefix="server-manager-vendor-") as temp:
        staged = Path(temp)
        shutil.copytree(ROOT / "vendor", staged / "vendor")
        (staged / "Transport").mkdir()
        shutil.copyfile(ROOT / "Transport/autoload.php", staged / "Transport/autoload.php")
        subprocess.run(
            [args.php, "-r", r'''
                require $argv[1];
                $prefix = 'Plugin\\ServerManager\\Vendor\\';
                foreach (['phpseclib3\\Net\\SSH2', 'ParagonIE\\ConstantTime\\Base64'] as $name) {
                    if (! class_exists($prefix . $name) || class_exists($name, false)) { exit(1); }
                }
            ''', str(staged / "Transport/autoload.php")],
            check=True,
        )
    print("Isolated SSH runtime verified")


if __name__ == "__main__":
    main()
