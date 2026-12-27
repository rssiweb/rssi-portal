-- Concession Check (rssi-member/concession_cleanup.php) in the Fee Portal menu, for Admin.
-- To give it to another role later, tick it in the Access Panel. Safe to run more than once.
INSERT INTO pages (page_name)
SELECT 'concession_cleanup.php'
WHERE NOT EXISTS (SELECT 1 FROM pages WHERE page_name = 'concession_cleanup.php');

UPDATE page_roles pr SET has_access = true
FROM pages p, roles r
WHERE pr.page_id = p.id AND pr.role_id = r.id
  AND p.page_name = 'concession_cleanup.php' AND r.role_name = 'Admin';

INSERT INTO page_roles (page_id, role_id, has_access)
SELECT p.id, r.id, true FROM pages p, roles r
WHERE p.page_name = 'concession_cleanup.php' AND r.role_name = 'Admin'
  AND NOT EXISTS (SELECT 1 FROM page_roles x WHERE x.page_id = p.id AND x.role_id = r.id);
