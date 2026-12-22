#!/usr/bin/env python3
"""Vérifier le contrôle `garde-auteur` : qui a écrit et poussé une PR vers `main`.

Le script est extrait du workflow, qui en porte toute la logique, puis exécuté face à une fausse API GitHub locale.
Aucune dépendance externe, aucun appel réseau sortant.
"""
import copy
import http.server
import json
import os
from pathlib import Path
import re
import subprocess
import sys
import tempfile
import textwrap
import threading
import unittest
import urllib.parse

RACINE = Path(__file__).resolve().parents[2]
WORKFLOW = RACINE / ".github/workflows/garde-auteur.yml"
# --- propre à ce dépôt --------------------------------------------------------------------------------------------
MANIFESTES = {"composer": ["app/composer.json", "app/composer.lock"], "npm_and_yarn": ["package.json", "package-lock.json"]}
DOCKERFILES = ["docker/php/Dockerfile", "docker/postgres/Dockerfile", "docker/liquibase/Dockerfile"]
BRANCHE_VERSION = "release-please--branches--main--components--scout-market"
FICHIERS_VERSION = ["version.txt", ".release-please-manifest.json", "app/config/services.yaml"]
# ------------------------------------------------------------------------------------------------------------------

DEPOT = "proprio/depot"
PROPRIETAIRE = "proprio"
TETE = "a" * 40
ANCIEN = "b" * 40
BOT = "dependabot[bot]"
ECO = next(iter(MANIFESTES))
PAGE = 2  # petite page : la pagination est toujours exercée


def script():
    trouve = re.search(r"^        run: \|\n((?:(?: {10}[^\n]*)?\n)+)", WORKFLOW.read_text(encoding="utf-8") + "\n", re.M)
    if trouve is None:
        raise AssertionError("bloc run introuvable")
    return textwrap.dedent(trouve[1])


def compte(login, genre="User"):
    return {"login": login, "type": genre}


def proprietaire():
    return compte(PROPRIETAIRE)


def app(login="une-app[bot]"):
    return compte(login, "Bot")


def commit(sha=TETE, auteur=None, committeur=None, verifie=False, brut="Une personne"):
    return {"sha": sha, "author": auteur, "committer": committeur,
            "commit": {"author": {"name": brut, "email": "p@example.org"},
                       "committer": {"name": brut, "email": "p@example.org"},
                       "verification": {"verified": verifie}}}


def commit_dependabot(sha=TETE, verifie=True, committeur="web-flow"):
    qui = compte(committeur, "Bot" if committeur == BOT else "User")
    return commit(sha, compte(BOT, "Bot"), qui, verifie, BOT)


def poussee(tete=TETE, acteur=None, genre="push"):
    return {"activity_type": genre, "after": tete, "actor": acteur or proprietaire()}


def modifies(*noms, statut="modified"):
    return [{"filename": nom, "status": statut} for nom in noms]


class Scenario:
    def __init__(self, branche="feat/une-branche", auteur=None, commits=None, fichiers=None, pousses=None):
        self.commits = commits if commits is not None else [commit(auteur=proprietaire(), committeur=proprietaire())]
        self.fichiers = fichiers if fichiers is not None else modifies("app/src/Exemple.php")
        self.pousses = pousses if pousses is not None else [poussee(genre="branch_creation")]
        cote = {"repo": {"full_name": DEPOT}}
        self.pr = {"number": 7, "state": "open", "user": auteur or proprietaire(),
                     "head": {"ref": branche, "sha": TETE, **copy.deepcopy(cote)},
                     "base": {"ref": "main", **copy.deepcopy(cote)},
                     "commits": len(self.commits), "changed_files": len(self.fichiers)}
        self.sha_evenement = TETE
        self.pr_relue = None      # ce que renvoient les lectures suivantes de la PR
        self.journal_en_retard = 0     # nombre de lectures de l'activité qui n'ont pas encore la poussée
        self.statut = {}            # chemin -> code HTTP d'erreur
        self.lien_suivant = None


def dependabot(eco=ECO, fichiers=None, **options):
    fichiers = fichiers if fichiers is not None else modifies(*MANIFESTES.get(eco, ["x"]))
    options.setdefault("commits", [commit_dependabot()])
    options.setdefault("pousses", [poussee(acteur=compte(BOT, "Bot"), genre="branch_creation")])
    return Scenario(branche=f"dependabot/{eco}/main/paquet-1.2.3", auteur=compte(BOT, "Bot"), fichiers=fichiers, **options)


def pr_version(fichiers=None, **options):
    return Scenario(branche=BRANCHE_VERSION, fichiers=fichiers if fichiers is not None else modifies(*FICHIERS_VERSION), **options)


class FauxGitHub(http.server.BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def do_GET(self):
        scenario, vus = self.server.scenario, self.server.vus
        url = urllib.parse.urlsplit(self.path)
        parametres = urllib.parse.parse_qs(url.query)
        vus.append((url.path, parametres, self.headers.get("Authorization")))
        for suffixe, code in scenario.statut.items():
            if url.path.endswith(suffixe):
                self.send_response(code)
                if code == 302:
                    self.send_header("Location", "/ailleurs")
                self.end_headers()
                return
        base = f"/repos/{DEPOT}"
        if url.path == f"{base}/pulls/7":
            lectures = sum(1 for chemin, _, _ in vus if chemin == url.path)
            return self.repondre(scenario.pr_relue if lectures > 1 and scenario.pr_relue else scenario.pr)
        if url.path == f"{base}/pulls/7/commits":
            return self.paginer(scenario.commits, url, parametres)
        if url.path == f"{base}/pulls/7/files":
            return self.paginer(scenario.fichiers, url, parametres)
        if url.path == f"{base}/activity":
            attendu = ["refs/heads/" + scenario.pr["head"]["ref"]]
            if parametres.get("ref") != attendu:
                return self.repondre([])
            if scenario.journal_en_retard > 0:
                scenario.journal_en_retard -= 1
                return self.repondre([])
            return self.paginer(scenario.pousses, url, parametres)
        self.send_response(404)
        self.end_headers()

    def paginer(self, lignes, url, parametres):
        debut = int(parametres.get("cursor", ["0"])[0])
        lien = None
        if debut + PAGE < len(lignes):
            parametres = {**parametres, "cursor": [str(debut + PAGE)]}
            hote = self.server.scenario.lien_suivant or f"http://127.0.0.1:{self.server.server_port}"
            lien = f'<{hote}{url.path}?{urllib.parse.urlencode(parametres, doseq=True)}>; rel="next"'
        self.repondre(lignes[debut:debut + PAGE], lien)

    def repondre(self, donnees, lien=None):
        corps = json.dumps(donnees).encode()
        self.send_response(200)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(corps)))
        if lien:
            self.send_header("Link", lien)
        self.end_headers()
        self.wfile.write(corps)


class GardeAuteurTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.server = http.server.ThreadingHTTPServer(("127.0.0.1", 0), FauxGitHub)
        threading.Thread(target=cls.server.serve_forever, daemon=True).start()
        cls.code = script()

    @classmethod
    def tearDownClass(cls):
        cls.server.shutdown()
        cls.server.server_close()

    def lancer(self, scenario, essai="1", acteur=PROPRIETAIRE):
        self.server.scenario, self.server.vus = scenario, []
        with tempfile.TemporaryDirectory() as dossier:
            evenement = Path(dossier, "event.json")
            evenement.write_text(json.dumps({"pull_request": {"number": 7, "head": {"sha": scenario.sha_evenement}}}))
            chemin = Path(dossier, "check.py")
            chemin.write_text(self.code, encoding="utf-8")
            env = {"PATH": os.environ["PATH"], "GITHUB_API_URL": f"http://127.0.0.1:{self.server.server_port}",
                   "GITHUB_REPOSITORY": DEPOT, "GITHUB_REPOSITORY_OWNER": PROPRIETAIRE, "GITHUB_EVENT_PATH": str(evenement),
                   "GH_TOKEN": "jeton-factice", "RUN_ATTEMPT": essai, "TRIGGERING_ACTOR": acteur,
                   "RETRY_SECONDS": "0", "PYTHONIOENCODING": "utf-8"}
            return subprocess.run([sys.executable, str(chemin)], env=env, cwd=dossier, capture_output=True, text=True,
                                  encoding="utf-8", timeout=60)

    def assert_admise(self, scenario, **kwargs):
        resultat = self.lancer(scenario, **kwargs)
        self.assertEqual(resultat.returncode, 0, resultat.stdout + resultat.stderr)
        self.assertIn("Admise", resultat.stdout)

    def assert_refusee(self, scenario, motif_attendu, **kwargs):
        resultat = self.lancer(scenario, **kwargs)
        self.assertEqual(resultat.returncode, 1, resultat.stdout + resultat.stderr)
        self.assertIn("::error::Refusée : ", resultat.stdout)
        self.assertIn(motif_attendu, resultat.stdout)
        self.assertNotIn("Traceback", resultat.stderr)

    # -- PR du propriétaire ----------------------------------------------------------------------------------------

    def test_pr_du_proprietaire_admise_avec_commits_non_signes(self):
        self.assert_admise(Scenario())
        self.assertTrue(all(autorisation == "Bearer jeton-factice" for _, _, autorisation in self.server.vus))

    def test_commit_local_sans_compte_lie_et_mise_a_jour_de_branche_admis(self):
        commits = [commit(ANCIEN), commit(TETE, proprietaire(), compte("web-flow"), True)]
        self.assert_admise(Scenario(commits=commits, pousses=[poussee(), poussee(ANCIEN, genre="branch_creation")]))

    def test_commit_dont_l_auteur_ou_le_committeur_est_une_app(self):
        for auteur, committeur in ((app(), proprietaire()), (proprietaire(), app()), (compte("autre[bot]"), proprietaire()),
                                  (proprietaire(), compte("x", "Bot"))):
            with self.subTest(auteur=auteur, committeur=committeur):
                commits = [commit(ANCIEN, auteur, committeur), commit(TETE, proprietaire(), proprietaire())]
                self.assert_refusee(Scenario(commits=commits), "commit venant d’une App")

    def test_nom_de_bot_dans_un_commit_sans_compte_lie(self):
        self.assert_refusee(Scenario(commits=[commit(brut="une-app[bot]")]), "commit venant d’une App")

    def test_poussee_d_une_app_meme_ancienne(self):
        for acteur in (app(), app("github-actions[bot]"), compte("quelqu-un")):
            with self.subTest(acteur=acteur):
                pousses = [poussee(), poussee(ANCIEN), poussee(ANCIEN, acteur), poussee(ANCIEN, genre="branch_creation")]
                self.assert_refusee(Scenario(pousses=pousses), "poussée d’un autre auteur")

    def test_branche_creee_par_une_app(self):
        self.assert_refusee(Scenario(pousses=[poussee(), poussee(ANCIEN, app(), "branch_creation")]), "poussée d’un autre auteur")

    def test_journal_qui_ne_remonte_pas_a_la_creation_de_la_branche(self):
        self.assert_refusee(Scenario(pousses=[poussee(), poussee(ANCIEN)]), "journal des poussées incomplet")

    def test_journal_trop_long(self):
        self.assert_refusee(Scenario(pousses=[poussee()] * (50 * PAGE + 1)), "liste trop longue")

    def test_la_tete_n_est_pas_forcement_le_dernier_commit_liste(self):
        commits = [commit(TETE, proprietaire(), proprietaire()), commit(ANCIEN, proprietaire(), proprietaire())]
        self.assert_admise(Scenario(commits=commits))

    def test_redirection_non_suivie(self):
        scenario = Scenario()
        scenario.statut = {"/pulls/7": 302}
        self.assert_refusee(scenario, "lecture impossible (HTTP 302)")

    def test_poussee_sans_auteur(self):
        self.assert_refusee(Scenario(pousses=[{"activity_type": "branch_creation", "after": TETE, "actor": None}]),
                     "poussée d’un autre auteur")

    def test_ce_qui_precede_la_derniere_creation_de_la_branche_est_ignore(self):
        pousses = [poussee(), poussee(ANCIEN, genre="branch_creation"), poussee(ANCIEN, app(), "force_push")]
        self.assert_admise(Scenario(pousses=pousses))

    def test_activite_vide_ou_en_retard(self):
        self.assert_refusee(Scenario(pousses=[]), "journal des poussées")
        self.assert_refusee(Scenario(pousses=[poussee(ANCIEN, genre="branch_creation")]), "journal des poussées")

    def test_activite_arrivee_a_la_relecture(self):
        scenario = Scenario()
        scenario.journal_en_retard = 2
        self.assert_admise(scenario)

    def test_autre_auteur_ou_app(self):
        for auteur in (compte("quelqu-un"), app(), compte(PROPRIETAIRE, "Bot"), compte(BOT)):
            with self.subTest(auteur=auteur):
                self.assert_refusee(Scenario(auteur=auteur), "auteur de la PR non admis")

    # -- état de la PR ----------------------------------------------------------------------------------------------

    def test_branche_d_un_fork(self):
        scenario = Scenario()
        scenario.pr["head"]["repo"] = {"full_name": "autre/depot"}
        self.assert_refusee(scenario, "branche hors du dépôt")

    def test_depot_source_disparu(self):
        scenario = Scenario()
        scenario.pr["head"]["repo"] = None
        self.assert_refusee(scenario, "branche hors du dépôt")

    def test_pr_fermee_ou_autre_base(self):
        scenario = Scenario()
        scenario.pr["state"] = "closed"
        self.assert_refusee(scenario, "PR non ouverte")
        scenario = Scenario()
        scenario.pr["base"]["ref"] = "autre"
        self.assert_refusee(scenario, "ne vise pas main")

    def test_tete_differente_de_l_evenement(self):
        scenario = Scenario()
        scenario.sha_evenement = ANCIEN
        self.assert_refusee(scenario, "modifiée")

    def test_tete_ou_base_modifiee_pendant_le_controle(self):
        for cote, cle, valeur, motif_attendu in (("head", "sha", ANCIEN, "modifiée"), ("base", "ref", "autre", "ne vise pas main")):
            with self.subTest(cote=cote):
                scenario = Scenario()
                scenario.pr_relue = copy.deepcopy(scenario.pr)
                scenario.pr_relue[cote][cle] = valeur
                self.assert_refusee(scenario, motif_attendu)

    def test_listes_incompletes(self):
        scenario = Scenario()
        scenario.pr["commits"] = 2
        self.assert_refusee(scenario, "liste des commits")
        scenario = Scenario(commits=[commit(ANCIEN)])
        self.assert_refusee(scenario, "liste des commits")
        scenario = dependabot()
        scenario.pr["changed_files"] = 3
        self.assert_refusee(scenario, "liste des fichiers")
        scenario = Scenario()
        scenario.pr["commits"] = 251
        self.assert_refusee(scenario, "liste des commits")

    def test_erreur_de_l_api(self):
        for suffixe in ("/pulls/7", "/commits", "/files", "/activity"):
            with self.subTest(suffixe=suffixe):
                scenario = dependabot()
                scenario.statut = {suffixe: 403}
                self.assert_refusee(scenario, "lecture impossible")

    def test_page_suivante_hors_de_l_api(self):
        scenario = Scenario(commits=[commit(ANCIEN), commit(ANCIEN), commit(TETE)])
        scenario.lien_suivant = "http://localhost:1"
        self.assert_refusee(scenario, "réponse inattendue")

    # -- Dependabot --------------------------------------------------------------------------------------------------

    def test_dependabot_manifestes_et_verrous(self):
        for eco in MANIFESTES:
            with self.subTest(eco=eco):
                self.assert_admise(dependabot(eco))

    def test_dependabot_rebase_par_lui_meme(self):
        pousses = [poussee(acteur=compte(BOT, "Bot"), genre="force_push"),
                    poussee(ANCIEN, compte(BOT, "Bot"), "branch_creation")]
        self.assert_admise(dependabot(pousses=pousses, commits=[commit_dependabot(committeur=BOT)]))

    def test_dependabot_commit_non_signe_ou_ajoute(self):
        self.assert_refusee(dependabot(commits=[commit_dependabot(verifie=False)]), "commit non signé par Dependabot")
        self.assert_refusee(dependabot(commits=[commit_dependabot(ANCIEN), commit(TETE, proprietaire(), proprietaire(), True)]),
                     "commit non signé par Dependabot")
        self.assert_refusee(dependabot(commits=[commit(TETE, compte(BOT, "Bot"), proprietaire(), True)]),
                     "commit non signé par Dependabot")

    def test_dependabot_poussee_d_un_autre(self):
        for acteur in (proprietaire(), app()):
            with self.subTest(acteur=acteur):
                pousses = [poussee(acteur=acteur), poussee(ANCIEN, compte(BOT, "Bot"), "branch_creation")]
                self.assert_refusee(dependabot(pousses=pousses), "poussée d’un autre auteur")

    def test_dependabot_fichier_hors_dependances(self):
        for nom in ("app/src/Exemple.php", ".github/workflows/ci.yml", "docker/php/Dockerfile",
                     "autre/package.json"):
            with self.subTest(nom=nom):
                self.assert_refusee(dependabot(fichiers=modifies(*MANIFESTES[ECO], nom)), "fichiers hors")

    def test_dependabot_ne_melange_pas_les_ecosystemes(self):
        if len(MANIFESTES) == 1:    # un écosystème que ce dépôt n'utilise pas n'est pas admis
            self.assert_refusee(dependabot("composer", modifies("composer.json", "composer.lock")), "écosystème")
            return
        premier, autre = MANIFESTES
        self.assert_refusee(dependabot(premier, modifies(MANIFESTES[autre][0])), "fichiers hors")

    def test_dependabot_fichier_ajoute_supprime_ou_renomme(self):
        nom = MANIFESTES[ECO][1]
        for statut in ("added", "removed", "renamed"):
            with self.subTest(statut=statut):
                self.assert_refusee(dependabot(fichiers=modifies(nom, statut=statut)), "fichiers hors")
        renomme = [{"filename": nom, "status": "modified", "previous_filename": "x"}]
        self.assert_refusee(dependabot(fichiers=renomme), "fichiers hors")

    def test_ecosysteme_inconnu_ou_branche_inattendue(self):
        self.assert_refusee(dependabot("pip"), "écosystème")
        scenario = dependabot()
        scenario.pr["head"]["ref"] = "feat/autre"
        self.assert_refusee(scenario, "écosystème")

    # -- actions et images : le propriétaire relance le contrôle ------------------------------------------------------

    def cas_sur_accord(self):
        yield "github_actions", modifies(".github/workflows/ci.yml")
        yield "docker", modifies(DOCKERFILES[0])

    def test_actions_et_images_attendent_le_proprietaire(self):
        for eco, fichiers in self.cas_sur_accord():
            with self.subTest(eco=eco):
                self.assert_refusee(dependabot(eco, fichiers), "relancer ce contrôle")
                self.assert_refusee(dependabot(eco, fichiers), "relancer ce contrôle", essai="2", acteur="quelqu-un")
                self.assert_refusee(dependabot(eco, fichiers), "relancer ce contrôle", essai="2", acteur="une-app[bot]")
                self.assert_refusee(dependabot(eco, fichiers), "relancer ce contrôle", essai="1", acteur=PROPRIETAIRE)
                self.assert_admise(dependabot(eco, fichiers), essai="2", acteur=PROPRIETAIRE)

    def test_chaque_dockerfile_du_depot_est_admis_apres_relance(self):
        self.assert_admise(dependabot("docker", modifies(*DOCKERFILES)), essai="2")

    def test_la_relance_ne_dispense_d_aucun_controle(self):
        for eco, fichiers in self.cas_sur_accord():
            with self.subTest(eco=eco):
                self.assert_refusee(dependabot(eco, fichiers + modifies("package.json")), "fichiers hors", essai="2")
                self.assert_refusee(dependabot(eco, fichiers, commits=[commit_dependabot(verifie=False)]), "commit non signé",
                             essai="2")
                self.assert_refusee(dependabot(eco, fichiers, pousses=[poussee(acteur=app(), genre="branch_creation")]),
                             "poussée d’un autre auteur",
                             essai="2")

    def test_la_relance_ne_repeche_pas_une_pr_refusee(self):
        self.assert_refusee(Scenario(pousses=[poussee(acteur=app(), genre="branch_creation")]), "poussée d’un autre auteur",
                     essai="2")

    # -- PR de release -------------------------------------------------------------------------------------------------

    def test_pr_de_release_limitee_a_ses_fichiers_de_version(self):
        self.assert_admise(pr_version())
        self.assert_refusee(pr_version(modifies(*FICHIERS_VERSION, "app/src/Autre.php")), "fichiers hors")
        self.assert_refusee(pr_version(modifies(*FICHIERS_VERSION, ".github/workflows/ci.yml")), "fichiers hors")
        self.assert_refusee(pr_version(modifies("version.txt", statut="added")), "fichiers hors")

    def test_pr_de_release_poussee_ou_commit_d_une_app(self):
        self.assert_refusee(pr_version(pousses=[poussee(acteur=app(), genre="branch_creation")]), "poussée d’un autre auteur")
        self.assert_refusee(pr_version(commits=[commit(auteur=app(), committeur=app())]), "commit venant d’une App")
        scenario = pr_version()
        scenario.pr["user"] = app()
        self.assert_refusee(scenario, "auteur de la PR non admis")


class DepotTest(unittest.TestCase):
    def setUp(self):
        self.texte = WORKFLOW.read_text(encoding="utf-8")

    def test_les_fichiers_de_version_de_release_please_sont_admis(self):
        configuration = json.loads((RACINE / "release-please-config.json").read_text(encoding="utf-8"))
        for paquet in configuration["packages"].values():
            for ajout in paquet.get("extra-files", []):
                self.assertIn(ajout if isinstance(ajout, str) else ajout["path"], FICHIERS_VERSION)

    def test_les_dockerfiles_suivis_par_dependabot_existent(self):
        for nom in DOCKERFILES:
            self.assertTrue((RACINE / nom).is_file(), nom)

    def test_les_dossiers_docker_de_dependabot_sont_couverts(self):
        blocs = (RACINE / ".github/dependabot.yml").read_text(encoding="utf-8").split("- package-ecosystem:")
        dossiers = []
        for bloc in blocs:
            if not bloc.strip().startswith("docker\n"):
                continue
            unique = re.search(r"\n    directory: (\S+)", bloc)
            liste = re.search(r"\n    directories:\n((?:      - \S+\n)+)", bloc)
            dossiers += [unique[1]] if unique else re.findall(r"- (\S+)", liste[1])
        self.assertTrue(dossiers)
        couverts = {str(Path(nom).parent).lstrip(".") for nom in DOCKERFILES}
        for dossier in dossiers:
            self.assertIn(dossier.strip("\"/"), couverts, dossier)

    def test_aucun_workflow_ne_peut_fabriquer_un_controle(self):
        # un contrôle requis n'est identifié que par son nom et par GitHub Actions : quel que soit son déclencheur,
        # aucun workflow ne doit pouvoir écrire un contrôle ou un statut, ni relancer un job.
        for chemin in WORKFLOW.parent.glob("*.y*ml"):
            texte = chemin.read_text(encoding="utf-8")
            with self.subTest(workflow=chemin.name):
                self.assertRegex(texte, r"(?m)^permissions:")
                self.assertNotRegex(texte, r"\b(checks|statuses|actions): *['\"]?write")
                self.assertNotIn("write-all", texte)

    def test_le_workflow_n_execute_rien_du_depot(self):
        self.assertNotIn("uses:", self.texte)
        self.assertNotIn("secrets.", self.texte)
        self.assertNotIn("${{", script())
        self.assertIn("        shell: python3 -I {0}\n", self.texte)

    def test_declencheur_droits_et_nom_du_controle(self):
        self.assertIn("on:\n  pull_request_target:\n    types: [opened, synchronize, reopened, edited, "
                      "ready_for_review]\n    branches: [main]\n\n", self.texte)
        self.assertIn("\npermissions:\n  contents: read\n  pull-requests: read\n\n", self.texte)
        self.assertEqual(self.texte.count("permissions:"), 1)
        self.assertIn("\njobs:\n  garde-auteur:\n    name: garde-auteur\n", self.texte)
        # un job sauté compte comme réussi pour un contrôle requis : aucune condition
        self.assertIsNone(re.search(r"^ +(- )?(if|continue-on-error):", self.texte.split("        run: |")[0], re.M))

    def test_aucun_autre_workflow_ne_porte_ce_nom(self):
        for chemin in WORKFLOW.parent.glob("*.y*ml"):
            if chemin != WORKFLOW:
                self.assertNotIn("garde-auteur:\n", chemin.read_text(encoding="utf-8"), chemin.name)
                self.assertNotRegex(chemin.read_text(encoding="utf-8"), r"name: *['\"]?garde-auteur", chemin.name)


if __name__ == "__main__":
    unittest.main()
