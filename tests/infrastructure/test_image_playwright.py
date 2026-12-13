#!/usr/bin/env python3
"""Vérifier l'image Playwright déclarée dans la CI pour le testeur de recette.

Le testeur de recette lit dans `.github/workflows/ci.yaml` exactement une ligne
`PLAYWRIGHT_IMAGE: mcr.microsoft.com/playwright:vX.Y.Z-noble@sha256:<digest>` et y lance
`./node_modules/.bin/playwright` installé depuis le verrou npm : sans cette ligne, il refuse
de tester la version ; avec une autre version que le paquet verrouillé, les navigateurs
de l'image ne correspondent pas. La CI elle-même installe les navigateurs depuis le paquet
(décision du 2026-12-08). Lecture du texte seule, sans dépendance externe.

Montée de `@playwright/test` : reporter la version dans la ligne et y mettre le digest
d'index multi-architecture (`docker buildx imagetools inspect <image>`, champ `Digest`).
"""
from pathlib import Path
import json
import re
import unittest

RACINE = Path(__file__).resolve().parents[2]
WORKFLOW = RACINE / ".github/workflows/ci.yaml"
VERROU = RACINE / "package-lock.json"
LIGNE = re.compile(r"^[ \t]*PLAYWRIGHT_IMAGE:[ \t]*(.*?)[ \t]*$", re.M)
MOTIF = re.compile(r"mcr\.microsoft\.com/playwright:v(\d+\.\d+\.\d+)-noble@sha256:[0-9a-f]{64}")


class ImagePlaywrightTest(unittest.TestCase):
    def setUp(self):
        self.valeurs = LIGNE.findall(WORKFLOW.read_text(encoding="utf-8"))

    def test_une_seule_ligne_au_format_attendu(self):
        self.assertEqual(len(self.valeurs), 1, "ci.yaml doit déclarer exactement une ligne PLAYWRIGHT_IMAGE")
        self.assertIsNotNone(MOTIF.fullmatch(self.valeurs[0]), f"image hors motif : {self.valeurs[0]}")

    def test_version_alignee_sur_le_verrou(self):
        trouve = MOTIF.fullmatch(self.valeurs[0]) if len(self.valeurs) == 1 else None
        self.assertIsNotNone(trouve, "ligne PLAYWRIGHT_IMAGE absente ou invalide")
        paquets = json.loads(VERROU.read_text(encoding="utf-8"))["packages"]
        for paquet in ("node_modules/@playwright/test", "node_modules/playwright", "node_modules/playwright-core"):
            with self.subTest(paquet=paquet):
                self.assertEqual(trouve.group(1), paquets.get(paquet, {}).get("version"),
                                 "PLAYWRIGHT_IMAGE doit porter la version verrouillée (voir la docstring)")


if __name__ == "__main__":
    unittest.main()
