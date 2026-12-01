-- Fix données : prospect 1996
--  - flag « Contacté » posé, date de premier contact au 2026-09-25,
--    contacté par idargaud ;
--  - vague 15 : date d'ajout et dates des étapes du pipeline au 2026-09-25.
--
-- À exécuter en production (aucun accès DB depuis l'environnement local).
-- Idempotent : relançable sans effet.

-- Contacté le 2026-09-25 par idargaud.
UPDATE prospect
SET contacte = 1,
    date_premier_contact = '2026-09-25',
    contacte_par_id = (SELECT id FROM user WHERE username = 'idargaud')
WHERE id = 1996;

-- Vague 8 du prospect : date d'ajout + dates des étapes saisies.
UPDATE prospect_sprint ps
JOIN sprint s ON s.id = ps.sprint_id
SET ps.date_ajout = '2026-09-25'
WHERE ps.prospect_id = 1996
  AND s.numero = 8;

UPDATE pipeline_valeur pv
JOIN prospect_sprint ps ON ps.id = pv.prospect_sprint_id
JOIN sprint s ON s.id = ps.sprint_id
SET pv.date = '2026-09-25'
WHERE ps.prospect_id = 1996
  AND s.numero = 8;

-- Vérifications :
-- SELECT id, contacte, date_premier_contact, contacte_par_id FROM prospect WHERE id = 1996;
-- SELECT s.numero, ps.date_ajout, pv.etape_id, pv.statut, pv.date
--   FROM prospect_sprint ps
--   JOIN sprint s ON s.id = ps.sprint_id
--   LEFT JOIN pipeline_valeur pv ON pv.prospect_sprint_id = ps.id
--  WHERE ps.prospect_id = 1996 AND s.numero = 8;