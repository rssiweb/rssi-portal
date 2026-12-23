<?php
/**
 * Reimbursement settings (reimbursement.php). Change these, not the code.
 */
return [
    // Mediclaim: set to true when RSSI starts offering it. Until then the option shows as "Coming soon".
    'mediclaim_enabled' => false,

    // Reimbursement heads
    'heads' => [
        'Business Meeting Expenses', 'Client Entertainment', 'Communication Expenses', 'Conference and Training Courses',
        'IT Peripherals', 'Local Conveyance', 'Marketing Expenses', 'Office Expense', 'Professional Membership',
        'Shift Working / Extended Hours', 'Staff Welfare', 'Student Welfare', 'Visa & Passport Expenses',
    ],

    // Mediclaim bill types and who can be the patient
    'mediclaim_bill_types' => ['Consultation', 'Medicines', 'Diagnostics / Tests', 'Hospitalisation', 'Other medical'],
    'mediclaim_relations'  => ['Self', 'Spouse', 'Child', 'Father', 'Mother'],

    // Limits per claim
    'max_bills'          => 20,
    'max_files_per_bill' => 5,
    'max_file_mb'        => 10,
    'max_bill_amount'    => 1000000,

    // Bill reading (Google Gemini, same key as the portal assistant): readings per person per day
    'ocr_per_day' => 80,

    // Google Drive folder for the bills
    'drive_folder' => '1MPw1VqHe_dvY3bZ-O1EWYYRsXGEx2wilyEGaCdHOq4HG2Fhg8qgNWfOejgB0USBGfZJNlnsC',
];
