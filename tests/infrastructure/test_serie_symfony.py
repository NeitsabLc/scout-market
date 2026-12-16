#!/usr/bin/env python3
"""Vérifier qu'aucun composant Symfony ne passe dans une série plus récente que celle du projet.

La série est celle d'`extra.symfony.require` (`app/composer.json`). Seul le plugin Flex applique ce
champ, et Dependabot résout sans lui : la section `conflict` de `composer.json` refuse donc la série
suivante pour chaque composant, dépendances indirectes comprises. Les correctifs de la série passent.
Lecture des fichiers seule, sans dépendance externe.

Nouveau composant : ajouter sa ligne à `conflict`. Changement de série : modifier ensemble
`extra.symfony.require`, les contraintes directes et `conflict`.
"""
from pathlib import Path
import json
import re
import unittest

APP = Path(__file__).resolve().parents[2] / "app"


class SerieSymfonyTest(unittest.TestCase):
    def setUp(self):
        self.manifeste = json.loads((APP / "composer.json").read_text(encoding="utf-8"))
        verrou = json.loads((APP / "composer.lock").read_text(encoding="utf-8"))
        serie = re.fullmatch(r"(\d+)\.(\d+)\.\*", self.manifeste["extra"]["symfony"]["require"])
        self.assertIsNotNone(serie, "extra.symfony.require doit avoir la forme « X.Y.* »")
        self.majeure, self.mineure = int(serie[1]), int(serie[2])
        # Les autres paquets symfony/* (flex, ux, polyfills, contrats) ont leur propre numérotation, plus basse.
        # Un composant resté dans une majeure antérieure n'est donc pas contrôlé.
        self.composants = {}
        for paquet in verrou["packages"] + verrou["packages-dev"]:
            version = re.match(r"v?(\d+)\.(\d+)\.", paquet["version"])
            if paquet["name"].startswith("symfony/") and version and int(version[1]) >= self.majeure:
                self.composants[paquet["name"]] = (int(version[1]), int(version[2]))

    def test_les_composants_verrouilles_sont_dans_la_serie(self):
        self.assertIn("symfony/framework-bundle", self.composants)
        ecarts = {nom: v for nom, v in self.composants.items() if v != (self.majeure, self.mineure)}
        self.assertEqual(ecarts, {}, "composants hors série : compléter `conflict` (voir la docstring)")

    def test_chaque_composant_refuse_la_serie_suivante(self):
        conflits = self.manifeste.get("conflict", {})
        attendu = f">={self.majeure}.{self.mineure + 1}"
        absents = sorted(nom for nom in self.composants if conflits.get(nom) != attendu)
        self.assertEqual(absents, [], f"lignes « {attendu} » à ajouter à `conflict`")


if __name__ == "__main__":
    unittest.main()
