--liquibase formatted sql

--changeset scout-market:V009-lien-distribution-a-duree-limitee splitStatements:true endDelimiter:;
--comment: Lien public de distribution valable un an ; les liens déjà distribués restent acceptés un an à compter de la migration

ALTER TABLE scout_market.configuration_distribution
    ADD COLUMN jeton_lien_public VARCHAR(64),
    ADD COLUMN expiration_jeton_lien_public TIMESTAMPTZ;

UPDATE scout_market.configuration_distribution
SET jeton_lien_public = jeton_distribution_publique::text,
    expiration_jeton_lien_public = NOW() + INTERVAL '1 year';

ALTER TABLE scout_market.configuration_distribution
    ALTER COLUMN jeton_lien_public SET NOT NULL,
    ALTER COLUMN expiration_jeton_lien_public SET NOT NULL,
    ADD CONSTRAINT uq_configuration_distribution_jeton_lien UNIQUE (jeton_lien_public);

--rollback ALTER TABLE scout_market.configuration_distribution DROP COLUMN expiration_jeton_lien_public, DROP COLUMN jeton_lien_public;
