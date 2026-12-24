-- Salary structure: % of monthly gross calculator
-- Safe to run more than once.

BEGIN;

-- 1) Keep the rules used to build each structure (so it can be copied / revised later)
ALTER TABLE salary_structures ADD COLUMN IF NOT EXISTS calc_config jsonb;
ALTER TABLE salary_structures ADD COLUMN IF NOT EXISTS monthly_gross numeric;

-- 2) Reusable templates (FT, Centre In-charge, …)
CREATE TABLE IF NOT EXISTS salary_templates (
    id          serial PRIMARY KEY,
    name        text NOT NULL UNIQUE,
    description text,
    config      jsonb NOT NULL,
    is_active   boolean NOT NULL DEFAULT true,
    created_by  varchar(20),
    created_at  timestamp NOT NULL DEFAULT now(),
    updated_by  varchar(20),
    updated_at  timestamp
);

-- 3) Components the new page uses, so payroll's dropdown knows them
INSERT INTO salary_components_master (name, component_type_id, is_fixed, is_taxable, is_active, is_in_library, created_at)
SELECT v.name, v.type_id, true, true, true, true, now()
FROM (VALUES
    ('Variable Pay', 2),
    ('Annual Performance Pay', 2),
    ('EPF - Employee', 4),
    ('ESI - Employee', 4),
    ('EPF - Employer', 3),
    ('ESI - Employer', 3)
) AS v(name, type_id)
WHERE NOT EXISTS (SELECT 1 FROM salary_components_master m WHERE lower(m.name) = lower(v.name) AND m.component_type_id = v.type_id);

-- 4) Starting templates, taken from the HR salary sheet
INSERT INTO salary_templates (name, description, config, created_by)
VALUES
('Full time (FT)', 'Basic 45%, HRA 23%, Travel 5%, Variable 21%, Annual Performance Pay 6% of monthly gross. Gems ₹3,000, Diwali ₹700, 18 leave days.',
 '{"version":1,"rows":[
   {"key":"basic","name":"Basic Salary","type_id":1,"rule":"pct","value":45,"payslip":true},
   {"key":"hra","name":"House Rent Allowance","type_id":1,"rule":"pct","value":23,"payslip":true},
   {"key":"travel","name":"Conveyance Allowance","type_id":1,"rule":"pct","value":5,"payslip":true},
   {"key":"var","name":"Variable Pay","type_id":2,"rule":"pct","value":21,"payslip":true},
   {"key":"app","name":"Annual Performance Pay","type_id":2,"rule":"pct","value":6,"payslip":false},
   {"key":"gems","name":"Gems","type_id":2,"rule":"fixed_year","value":3000,"payslip":false},
   {"key":"leave","name":"Leaves","type_id":3,"rule":"leave","value":18,"payslip":false},
   {"key":"diwali","name":"Diwali Gift","type_id":3,"rule":"fixed_year","value":700,"payslip":false},
   {"key":"comm","name":"Communication Allowance","type_id":3,"rule":"fixed_year","value":0,"payslip":false}],
  "epf":{"on":false,"emp":12,"er":12},"esi":{"on":false,"emp":0.75,"er":3.25}}'::jsonb, 'system'),
('Centre In-charge (CIC)', 'Same split as FT. Gems ₹5,000, Diwali ₹1,000, Communication ₹6,360 a year, 18 leave days.',
 '{"version":1,"rows":[
   {"key":"basic","name":"Basic Salary","type_id":1,"rule":"pct","value":45,"payslip":true},
   {"key":"hra","name":"House Rent Allowance","type_id":1,"rule":"pct","value":23,"payslip":true},
   {"key":"travel","name":"Conveyance Allowance","type_id":1,"rule":"pct","value":5,"payslip":true},
   {"key":"var","name":"Variable Pay","type_id":2,"rule":"pct","value":21,"payslip":true},
   {"key":"app","name":"Annual Performance Pay","type_id":2,"rule":"pct","value":6,"payslip":false},
   {"key":"gems","name":"Gems","type_id":2,"rule":"fixed_year","value":5000,"payslip":false},
   {"key":"leave","name":"Leaves","type_id":3,"rule":"leave","value":18,"payslip":false},
   {"key":"diwali","name":"Diwali Gift","type_id":3,"rule":"fixed_year","value":1000,"payslip":false},
   {"key":"comm","name":"Communication Allowance","type_id":3,"rule":"fixed_year","value":6360,"payslip":false}],
  "epf":{"on":false,"emp":12,"er":12},"esi":{"on":false,"emp":0.75,"er":3.25}}'::jsonb, 'system')
ON CONFLICT (name) DO NOTHING;

COMMIT;
