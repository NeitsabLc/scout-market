#!/usr/bin/env python3
"""Check the production logging settings held outside the application."""
from pathlib import Path
import re
import unittest

ROOT = Path(__file__).resolve().parents[2]
COMPOSE = ROOT / "compose.prod.yaml"


class JournauxProductionTest(unittest.TestCase):
    def test_every_log_tmpfs_has_a_bounded_size(self):
        mounts = re.findall(r"^\s*-\s*(/var/www/app/var/log\S*)\s*$", COMPOSE.read_text(), re.MULTILINE)
        self.assertEqual(len(mounts), 2, "expected the php and maintenance log mounts")
        for mount in mounts:
            options = mount.partition(":")[2].split(",")
            with self.subTest(mount=mount):
                self.assertTrue(any(re.fullmatch(r"size=[1-9]\d*[kmg]", option) for option in options))

    def test_long_log_lines_are_not_cut_by_php_fpm(self):
        dockerfile = (ROOT / "docker/php/Dockerfile").read_text()
        production = dockerfile.split(" AS php-production", 1)[1].split("\nFROM ", 1)[0]
        self.assertIn("COPY docker/php/php-fpm.conf /usr/local/etc/php-fpm.d/zz-scout-market.conf", production)
        settings = (ROOT / "docker/php/php-fpm.conf").read_text()
        limit = re.search(r"^log_limit\s*=\s*(\d+)\s*$", settings, re.MULTILINE)
        self.assertIsNotNone(limit)
        self.assertGreaterEqual(int(limit[1]), 65536)


if __name__ == "__main__":
    unittest.main()
