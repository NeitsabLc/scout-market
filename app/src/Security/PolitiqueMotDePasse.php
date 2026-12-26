<?php

declare(strict_types=1);

namespace App\Security;

final class PolitiqueMotDePasse
{
    private const LONGUEUR_MINIMALE = 12;
    private const CLASSES_EXIGEES = ['/[a-z]/', '/[A-Z]/', '/\d/', '/[^a-zA-Z0-9]/'];

    /** @return list<string> */
    public function erreurs(string $motDePasse, string $confirmation): array
    {
        $erreurs = [];
        if (!$this->respecteLaPolitique($motDePasse)) {
            $erreurs[] = 'Le mot de passe doit contenir au moins 12 caractères, une minuscule, une majuscule, un chiffre et un caractère spécial.';
        }
        if ($motDePasse !== $confirmation) {
            $erreurs[] = 'Les deux mots de passe ne correspondent pas.';
        }

        return $erreurs;
    }

    private function respecteLaPolitique(string $motDePasse): bool
    {
        if (mb_strlen($motDePasse) < self::LONGUEUR_MINIMALE) {
            return false;
        }

        foreach (self::CLASSES_EXIGEES as $classe) {
            if (!preg_match($classe, $motDePasse)) {
                return false;
            }
        }

        return true;
    }
}
