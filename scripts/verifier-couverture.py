#!/usr/bin/env python3
"""Échoue si la couverture des lignes d'un rapport Clover passe sous le seuil (rapport lu sur l'entrée standard)."""

import sys
import xml.etree.ElementTree as ElementTree


def main() -> int:
    seuil = float(sys.argv[1])
    mesures = ElementTree.parse(sys.stdin).getroot().find("project/metrics")
    lignes = int(mesures.get("statements"))
    couvertes = int(mesures.get("coveredstatements"))
    taux = 100 * couvertes / lignes if lignes else 0.0

    print(f"Couverture des lignes : {taux:.2f} % ({couvertes}/{lignes}), seuil : {seuil:g} %.")
    if taux < seuil:
        print("Couverture des tests PHP sous le seuil plancher.", file=sys.stderr)
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(main())
