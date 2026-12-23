--liquibase formatted sql

--changeset scout-market:V008-compte-technique-sans-mot-de-passe splitStatements:true endDelimiter:;
--comment: Le compte technique ne se connecte pas : il n'a pas de mot de passe

UPDATE scout_market.utilisateur
SET mot_de_passe = '!', updated_at = NOW()
WHERE email = 'saisie-consommation@scout-market.local'
  AND mot_de_passe = '$2y$13$c7t8yYrYN.Uc2XT9rs9cReNewx29NZ8Hl0XeG/p1kozsGbIz9tHl2';

--rollback empty
