<?php
// Modals for the health hub. Field names match the existing save / report endpoints.
$P = $HUB['person'];
$p = strtolower($P);
$scriptField = $isCommunity ? '<input type="hidden" name="current_script" value="community_care">' : '';
?>
<!-- Add health check -->
<div class="modal fade hh-modal" id="addHealthRecordModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <form class="modal-content" id="healthRecordForm" action="save_health_record.php" method="POST">
            <div class="modal-header"><h5 class="modal-title"><i class="bi bi-clipboard2-pulse"></i> New health check</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
            <div class="modal-body">
                <input type="hidden" name="source_tab" value="<?= $h($tab) ?>">
                <input type="hidden" name="academic_year" value="<?= $h($selectedAY) ?>">
                <div class="row g-3">
                    <div class="col-md-8"><label class="form-label"><?= $P ?></label>
                        <select class="form-select" id="studentSelect" name="student_id" required></select>
                        <?php if ($isCommunity): ?><div class="form-text">First visit? <a href="register_beneficiary.php" target="_blank">Register the beneficiary</a> first.</div><?php endif; ?>
                    </div>
                    <div class="col-md-4"><label class="form-label">Date</label><input type="date" class="form-control" name="record_date" required value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>"></div>
                    <div class="col-md-4"><label class="form-label">Height (cm)</label><input type="number" step="0.1" min="30" max="250" class="form-control" id="height" name="height_cm" required></div>
                    <div class="col-md-4"><label class="form-label">Weight (kg)</label><input type="number" step="0.1" min="2" max="250" class="form-control" id="weight" name="weight_kg" required></div>
                    <div class="col-md-4"><label class="form-label">BMI <span class="hh-sub fw-normal">(worked out)</span></label><input type="number" step="0.1" class="form-control" id="bmi" name="bmi" readonly tabindex="-1"></div>
                    <div class="col-md-4"><label class="form-label">Blood pressure</label><input type="text" class="form-control" name="blood_pressure" placeholder="e.g. 110/70" pattern="\s*\d{2,3}\s*/\s*\d{2,3}\s*" title="Write it as systolic/diastolic, e.g. 110/70"></div>
                    <div class="col-md-4"><label class="form-label">Vision – left eye</label><input type="text" class="form-control" name="vision_left" placeholder="e.g. 20/20"></div>
                    <div class="col-md-4"><label class="form-label">Vision – right eye</label><input type="text" class="form-control" name="vision_right" placeholder="e.g. 20/20"></div>
                    <div class="col-12"><label class="form-label">Notes</label><textarea class="form-control" name="health_notes" rows="2" placeholder="Anything the doctor or parent should know"></textarea></div>
                    <div class="col-12">
                        <div class="p-3 rounded" style="background:var(--soft)">
                            <label class="form-label d-block">ABHA card (Ayushman Bharat Health Account)</label>
                            <div class="form-check form-check-inline"><input class="form-check-input" type="radio" name="abha_status" id="abhaYes" value="yes" required><label class="form-check-label" for="abhaYes">Has an ABHA card</label></div>
                            <div class="form-check form-check-inline"><input class="form-check-input" type="radio" name="abha_status" id="abhaNo" value="no"><label class="form-check-label" for="abhaNo">No ABHA card yet</label></div>
                            <div id="appointmentSection" class="row g-2 mt-1" style="display:none">
                                <div class="col-md-6"><label class="form-label">Appointment date for ABHA registration</label><input type="date" class="form-control" name="appointment_date" min="<?= date('Y-m-d') ?>"></div>
                                <div class="col-md-6"><label class="form-label">Time</label><input type="time" class="form-control" name="appointment_time"></div>
                                <div class="col-12 hh-sub">Our team will help create the ABHA card at this appointment.</div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-footer"><button type="button" class="hh-btn soft" data-bs-dismiss="modal">Cancel</button><button type="submit" class="hh-btn blue"><i class="bi bi-check2"></i> Save health check</button></div>
        </form>
    </div>
</div>

<!-- Add period record -->
<div class="modal fade hh-modal" id="addPeriodRecordModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form class="modal-content" id="periodRecordForm" action="save_period_record.php" method="POST">
            <div class="modal-header"><h5 class="modal-title"><i class="bi bi-calendar-heart"></i> New period record</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
            <div class="modal-body">
                <input type="hidden" name="current_tab" value="period-tracking">
                <input type="hidden" name="academic_year" value="<?= $h($selectedAY) ?>">
                <div class="row g-3">
                    <div class="col-12"><label class="form-label"><?= $P ?> <span class="hh-sub fw-normal">(female only)</span></label><select class="form-select" id="periodStudentSelect" name="student_id" required></select></div>
                    <div class="col-md-4"><label class="form-label">Recorded on</label><input type="date" class="form-control" name="record_date" required value="<?= date('Y-m-d') ?>"></div>
                    <div class="col-md-4"><label class="form-label">Cycle start</label><input type="date" class="form-control" id="cycleStart" name="cycle_start_date" required max="<?= date('Y-m-d') ?>"></div>
                    <div class="col-md-4"><label class="form-label">Cycle end <span class="hh-sub fw-normal">(if over)</span></label><input type="date" class="form-control" id="cycleEnd" name="cycle_end_date"></div>
                    <div class="col-12"><label class="form-label">Symptoms</label><textarea class="form-control" name="symptoms" rows="2" placeholder="e.g. cramps, headache"></textarea></div>
                    <div class="col-12"><label class="form-label">Notes</label><textarea class="form-control" name="notes" rows="2"></textarea></div>
                </div>
            </div>
            <div class="modal-footer"><button type="button" class="hh-btn soft" data-bs-dismiss="modal">Cancel</button><button type="submit" class="hh-btn blue"><i class="bi bi-check2"></i> Save record</button></div>
        </form>
    </div>
</div>

<!-- Pad distribution -->
<div class="modal fade hh-modal" id="addPadDistributionModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form class="modal-content" id="padDistributionForm" action="save_pad_distribution.php" method="POST">
            <div class="modal-header"><h5 class="modal-title"><i class="bi bi-box-seam"></i> Distribute sanitary pads</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
            <div class="modal-body">
                <input type="hidden" name="current_tab" value="pad-distribution">
                <input type="hidden" name="academic_year" value="<?= $h($selectedAY) ?>">
                <?php if (!empty($filters['class'])): ?><input type="hidden" name="current_class" value="<?= $h($filters['class']) ?>"><?php endif; ?>
                <?php if (!empty($filters['month'])): ?><input type="hidden" name="current_month" value="<?= $h($filters['month']) ?>"><?php endif; ?>
                <div class="row g-3">
                    <div class="col-12" id="padPickWrap"><label class="form-label"><?= $HUB['people'] ?> <span class="hh-sub fw-normal">(female only – pick one or more)</span></label>
                        <select id="padStudentSelect" name="student_ids[]" class="form-select" multiple required></select></div>
                    <?php if (!$isCommunity): ?>
                        <div class="col-12"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="bulkDistribution" name="bulk_distribution"><label class="form-check-label" for="bulkDistribution">Give to every girl in a class</label></div></div>
                        <div class="col-12" id="bulkDistributionOptions" style="display:none"><label class="form-label">Class</label>
                            <select class="form-select" id="bulkClassSelect" name="bulk_class"><option value="">Choose class</option><?php foreach ($classes as $c): ?><option value="<?= $h($c) ?>"><?= $h($c) ?></option><?php endforeach; ?></select></div>
                    <?php endif; ?>
                    <div class="col-md-6"><label class="form-label">Date</label><input type="date" class="form-control" name="distribution_date" required value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>"></div>
                    <div class="col-md-6"><label class="form-label">Packs per <?= $p ?></label><input type="number" class="form-control" name="quantity" value="1" min="1" max="50" required></div>
                </div>
            </div>
            <div class="modal-footer"><button type="button" class="hh-btn soft" data-bs-dismiss="modal">Cancel</button><button type="submit" class="hh-btn blue"><i class="bi bi-check2"></i> Save distribution</button></div>
        </form>
    </div>
</div>

<?php
$reportDates = '<div class="col-md-6"><label class="form-label">From</label><input type="date" class="form-control" name="from_date" value="' . $h($ayStart) . '"></div>'
    . '<div class="col-md-6"><label class="form-label">To</label><input type="date" class="form-control" name="to_date" value="' . $h($ayEnd) . '"></div>';
$classPick = $isCommunity ? '' : '<div class="col-md-6"><label class="form-label">Class</label><select class="form-select" name="class"><option value="">All classes</option>'
    . implode('', array_map(fn($c) => '<option value="' . $h($c) . '">' . $h($c) . '</option>', $classes)) . '</select></div>';
$reports = [
    ['growthReportModal', 'generate_growth_report.php', 'Growth comparison report', '<div class="col-md-6"><label class="form-label">Measure</label><select class="form-select" name="metric"><option value="height">Height</option><option value="weight">Weight</option><option value="bmi">BMI</option></select></div>'
        . ($isCommunity ? '' : '<div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" id="compareAY" name="compare_academic_years"><label class="form-check-label" for="compareAY">Compare with the previous academic year</label></div></div>')],
    ['periodReportModal', 'generate_period_report.php', 'Period tracking report', '<div class="col-md-6"><label class="form-label">Report type</label><select class="form-select" name="report_type"><option value="summary">Summary</option><option value="detailed">Detailed</option><option value="irregularities">Irregularities</option></select></div>'],
    ['padReportModal', 'generate_pad_report.php', 'Pad distribution report', '<div class="col-md-6"><label class="form-label">Report type</label><select class="form-select" name="report_type"><option value="monthly">Monthly summary</option><option value="yearly">Yearly summary</option><option value="student">By ' . $p . '</option></select></div>'],
];
foreach ($reports as [$id, $action, $title, $extra]): ?>
    <div class="modal fade hh-modal" id="<?= $id ?>" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog">
            <form class="modal-content" action="<?= $action ?>" method="POST" target="_blank">
                <div class="modal-header"><h5 class="modal-title"><?= $title ?></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body">
                    <input type="hidden" name="academic_year" value="<?= $h($selectedAY) ?>"><?= $scriptField ?>
                    <div class="row g-3"><?= $classPick . $extra . $reportDates ?></div>
                    <div class="hh-sub mt-3">The report opens in a new tab.</div>
                </div>
                <div class="modal-footer"><button type="button" class="hh-btn soft" data-bs-dismiss="modal">Cancel</button><button type="submit" class="hh-btn blue"><i class="bi bi-file-earmark-text"></i> Create report</button></div>
            </form>
        </div>
    </div>
<?php endforeach; ?>

<!-- View / print -->
<div class="modal fade hh-modal" id="viewRecordModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header"><h5 class="modal-title" id="viewModalTitle">Record</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
            <div class="modal-body" id="viewRecordContent"></div>
            <div class="modal-footer"><button type="button" class="hh-btn soft" data-bs-dismiss="modal">Close</button><button type="button" class="hh-btn blue" id="printRecordBtn"><i class="bi bi-printer"></i> Print</button></div>
        </div>
    </div>
</div>

<!-- Edit -->
<div class="modal fade hh-modal" id="editRecordModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <form class="modal-content" id="editRecordForm">
            <div class="modal-header"><h5 class="modal-title" id="editModalTitle">Edit record</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
            <div class="modal-body" id="editRecordContent"></div>
            <div class="modal-footer"><button type="button" class="hh-btn soft" data-bs-dismiss="modal">Cancel</button><button type="submit" class="hh-btn blue"><i class="bi bi-check2"></i> Save changes</button></div>
        </form>
    </div>
</div>

<!-- Add symptoms -->
<div class="modal fade hh-modal" id="addSymptomsModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form class="modal-content" id="symptomsForm" action="add_symptoms.php" method="POST">
            <div class="modal-header"><h5 class="modal-title">Add symptoms</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
            <div class="modal-body">
                <input type="hidden" name="record_id" id="periodRecordId">
                <label class="form-label">Symptoms</label>
                <textarea class="form-control" name="symptoms" rows="3" required placeholder="e.g. cramps on day 2"></textarea>
                <div class="hh-sub mt-2">These are added to the symptoms already recorded.</div>
            </div>
            <div class="modal-footer"><button type="button" class="hh-btn soft" data-bs-dismiss="modal">Cancel</button><button type="submit" class="hh-btn blue"><i class="bi bi-check2"></i> Save</button></div>
        </form>
    </div>
</div>

<!-- Photo -->
<div class="modal fade hh-modal" id="photoModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content"><div class="modal-body text-center p-2"><img id="photoModalImg" src="" alt="" style="max-width:100%;max-height:75vh;border-radius:12px"></div></div>
    </div>
</div>

<!-- How status is worked out -->
<div class="modal fade hh-modal" id="healthStatusModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header"><h5 class="modal-title">How the health status is worked out</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
            <div class="modal-body" style="font-size:14px">
                <h6 class="fw-bold">BMI – children (4–15 years)</h6>
                <p class="mb-1">Compared with CDC / WHO growth charts for the child's age:</p>
                <ul>
                    <li><span class="hh-chip info">Underweight</span> below the 5th percentile</li>
                    <li><span class="hh-chip ok">Normal</span> 5th – 85th percentile</li>
                    <li><span class="hh-chip warn">Overweight</span> 85th – 95th percentile</li>
                    <li><span class="hh-chip bad">Obese</span> above the 95th percentile</li>
                </ul>
                <p class="hh-sub">Examples (5th / 85th / 95th): age 4 = 14.0 / 16.8 / 17.8 · age 8 = 13.5 / 18.5 / 21.0 · age 12 = 15.5 / 21.5 / 25.0 · age 15 = 17.0 / 23.0 / 27.0</p>
                <h6 class="fw-bold">BMI – adults (16–75 years)</h6>
                <ul>
                    <li><span class="hh-chip info">Underweight</span> below 18.5</li>
                    <li><span class="hh-chip ok">Normal</span> 18.5 – 24.9</li>
                    <li><span class="hh-chip warn">Overweight</span> 25 – 29.9</li>
                    <li><span class="hh-chip bad">Obese</span> 30 or more</li>
                </ul>
                <h6 class="fw-bold">Blood pressure</h6>
                <ul>
                    <li><span class="hh-chip info">Low BP</span> below 90/60</li>
                    <li><span class="hh-chip ok">Normal</span> below 120/80</li>
                    <li><span class="hh-chip warn">Elevated BP</span> 120–129 / below 85</li>
                    <li><span class="hh-chip bad">High BP</span> 130/85 or more (Indian guidance)</li>
                </ul>
                <h6 class="fw-bold">Vision</h6>
                <ul>
                    <li><span class="hh-chip ok">Normal</span> 20/20 to 20/40 in both eyes</li>
                    <li><span class="hh-chip warn">Vision concern</span> either eye worse than 20/40</li>
                </ul>
                <div class="alert alert-light border mb-0"><i class="bi bi-lightbulb text-warning"></i> This is a screening guide only. Please refer anyone flagged to a doctor.</div>
            </div>
        </div>
    </div>
</div>
