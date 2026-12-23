-- Student export (student.php > Export): which fields can be exported, by which roles, and masked or not.
-- Managed by Admin on student_export_settings.php. Run once. Safe to run again (keeps changes made on the settings page).

CREATE TABLE IF NOT EXISTS student_export_fields (
    id          SERIAL PRIMARY KEY,
    field_key   TEXT NOT NULL UNIQUE,          -- column name of rssimyprofile_student, or a calculated field (see student_export_util.php)
    label       TEXT NOT NULL,                 -- column heading in the CSV
    group_name  TEXT NOT NULL DEFAULT 'Other', -- group in the export window
    source      TEXT NOT NULL DEFAULT 'column' CHECK (source IN ('column', 'computed')),
    sort_order  INTEGER NOT NULL DEFAULT 100,
    active      BOOLEAN NOT NULL DEFAULT true,
    updated_by  TEXT,
    updated_on  TIMESTAMP NOT NULL DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS student_export_field_roles (
    field_id   INTEGER NOT NULL REFERENCES student_export_fields(id) ON DELETE CASCADE,
    role_name  TEXT NOT NULL,                  -- roles.role_name
    can_export BOOLEAN NOT NULL DEFAULT false,
    masked     BOOLEAN NOT NULL DEFAULT false, -- show only the last 4 characters (XXXXXXXX1234)
    PRIMARY KEY (field_id, role_name)
);

-- Starting set: everything the old export had, plus more columns and the photo URL (Admin only)
INSERT INTO student_export_fields (field_key, label, group_name, source, sort_order) VALUES
    ('student_id',               'Student Id',              'Basic',             'column',   10),
    ('studentname',              'Name',                    'Basic',             'column',   20),
    ('category',                 'Category',                'Basic',             'column',   30),
    ('class',                    'Class',                   'Basic',             'column',   40),
    ('age',                      'Age',                     'Basic',             'computed', 50),
    ('dateofbirth',              'Date of Birth',           'Basic',             'column',   55),
    ('gender',                   'Gender',                  'Basic',             'column',   60),
    ('caste',                    'Caste',                   'Basic',             'column',   70),
    ('filterstatus',             'Status',                  'Basic',             'column',   80),
    ('contact',                  'Contact',                 'Contact',           'column',  110),
    ('alternate_number',         'Alternate Number',        'Contact',           'column',  120),
    ('emailaddress',             'Email',                   'Contact',           'column',  130),
    ('postaladdress',            'Address',                 'Contact',           'column',  140),
    ('permanentaddress',         'Permanent Address',       'Contact',           'column',  150),
    ('emergency_contact_name',   'Emergency Contact Name',  'Contact',           'column',  160),
    ('emergency_contact_number', 'Emergency Contact Number','Contact',           'column',  170),
    ('guardiansname',            'Guardian Name',           'Family',            'column',  210),
    ('relationwithstudent',      'Relation with Student',   'Family',            'column',  220),
    ('guardianaadhar',           'Parent Aadhaar',          'Family',            'column',  230),
    ('totalnumberoffamilymembers','Family Members',         'Family',            'column',  240),
    ('familymonthlyincome',      'Family Monthly Income',   'Family',            'column',  250),
    ('access_category',          'Access',                  'Admission & plan',  'column',  310),
    ('type_of_admission',        'Plan',                    'Admission & plan',  'column',  320),
    ('doa',                      'DOA',                     'Admission & plan',  'column',  330),
    ('effectivefrom',            'DOT',                     'Admission & plan',  'column',  340),
    ('location_name',            'Location',                'Admission & plan',  'computed',350),
    ('module',                   'Module',                  'Admission & plan',  'column',  360),
    ('remarks',                  'Remarks',                 'Admission & plan',  'column',  370),
    ('nameoftheschool',          'School',                  'School',            'column',  410),
    ('medium',                   'Medium',                  'School',            'column',  420),
    ('nameoftheboard',           'Board',                   'School',            'column',  430),
    ('studentaadhar',            'Student Aadhaar',         'Documents',         'column',  510),
    ('aadhaar_doc',              'Student Aadhaar Doc',     'Documents',         'computed',520),
    ('caste_doc',                'Caste Doc',               'Documents',         'computed',530),
    ('form_1a',                  'Form 1A Available',       'Forms',             'computed',610),
    ('form_1b',                  'Form 1B Available',       'Forms',             'computed',620),
    ('photourl',                 'Photo URL',               'Photo',             'column',  710)
ON CONFLICT (field_key) DO NOTHING;

-- Admin: every field; Aadhaar shown in full
INSERT INTO student_export_field_roles (field_id, role_name, can_export, masked)
SELECT f.id, 'Admin', true, false FROM student_export_fields f
ON CONFLICT (field_id, role_name) DO NOTHING;

-- Offline Manager: everything except photo URL and family income; Aadhaar masked (as the old export did)
INSERT INTO student_export_field_roles (field_id, role_name, can_export, masked)
SELECT f.id, 'Offline Manager', f.field_key NOT IN ('photourl', 'familymonthlyincome'), f.field_key IN ('studentaadhar', 'guardianaadhar')
FROM student_export_fields f
ON CONFLICT (field_id, role_name) DO NOTHING;

-- Pages: who can export (Access Panel) and who manages the fields
INSERT INTO pages (page_name) VALUES ('student_export.php') ON CONFLICT (page_name) DO NOTHING;
INSERT INTO pages (page_name) VALUES ('student_export_settings.php') ON CONFLICT (page_name) DO NOTHING;
INSERT INTO page_roles (page_id, role_id, has_access)
SELECT p.id, r.id, true FROM pages p, roles r
WHERE p.page_name = 'student_export.php' AND r.role_name IN ('Admin', 'Offline Manager')
ON CONFLICT (page_id, role_id) DO UPDATE SET has_access = true;
INSERT INTO page_roles (page_id, role_id, has_access)
SELECT p.id, r.id, true FROM pages p, roles r
WHERE p.page_name = 'student_export_settings.php' AND r.role_name = 'Admin'
ON CONFLICT (page_id, role_id) DO UPDATE SET has_access = true;
