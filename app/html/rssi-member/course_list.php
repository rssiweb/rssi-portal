<?php
// Course display. Uses $resultArr1, $data, $con, $associatenumber and the filter variables from the main page.
$e = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES);
?>
<?php
// ADJUST THIS LINE to match how your database marks a mandatory course.
$isMandatory = fn($c) => in_array(strtolower((string) ($c['is_mandatory'] ?? '')), ['t', 'true', '1', 'yes'], true);
?>
<style>
    .course {
        border: 1px solid #e5e7eb;
        border-radius: 16px;
        padding: 22px;
        display: flex;
        flex-direction: column;
        height: 100%;
        background: #fff;
    }

    .pill {
        display: inline-block;
        font-size: 13px;
        padding: 3px 11px;
        border-radius: 20px;
        margin: 0 4px 6px 0;
    }

    .p-type {
        background: #eef2ff;
        color: #3730a3;
    }

    .p-id {
        background: #ecfeff;
        color: #0e7490;
    }

    .p-mandatory {
        background: #f3e8ff;
        color: #7e22ce;
    }

    .p-Completed {
        background: #ecfdf5;
        color: #047857;
    }

    .p-Incomplete {
        background: #fffbeb;
        color: #92400e;
    }

    .p-Expired {
        background: #fef2f2;
        color: #b91c1c;
    }

    .meta {
        display: flex;
        flex-wrap: wrap;
        gap: 8px 20px;
        color: #374151;
        margin: 10px 0 14px;
    }

    .meta i,
    .link-indigo {
        color: #4f46e5;
    }

    .btn-indigo {
        background: #4f46e5;
        color: #fff;
        border-radius: 10px;
        padding: 10px;
        font-weight: 600;
    }

    .btn-indigo:hover,
    .btn-indigo:focus {
        background: #4338ca;
        color: #fff;
    }

    #statusFilters .btn.active {
        background: #4f46e5;
        border-color: #4f46e5;
        color: #fff;
    }
</style>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11.14.5/dist/sweetalert2.all.min.js"></script>

<?php if ($resultArr1 != null) : ?>
    <div class="row g-2 align-items-center my-3">
        <div class="col-lg-6">
            <input type="search" id="quickSearch" class="form-control" placeholder="Quick search by course name or ID" aria-label="Quick search by course name or ID">
        </div>
        <div class="col-lg-6 text-lg-end" id="statusFilters">
            <?php foreach (['All', 'Mandatory', 'Completed', 'Incomplete', 'Expired'] as $s) : ?>
                <button type="button" class="btn btn-sm btn-outline-secondary<?= $s === 'All' ? ' active' : '' ?>" data-filter="<?= $s ?>"><?= $s ?> <span class="badge bg-light text-dark"></span></button>
            <?php endforeach; ?>
        </div>
    </div>

    <div class="row row-cols-1 row-cols-md-2 row-cols-xxl-3 g-3">
        <?php foreach ($resultArr1 as $array) :
            $courseId = $array['courseid'];
            $userAttempt = null;
            foreach ($data as $row) {
                if ($row['courseid'] === $courseId) {
                    $userAttempt = $row;
                    break;
                }
            }
            $mandatory = $isMandatory($array);
            $passed = $userAttempt && $userAttempt['status'] === 'Completed';
            // Incomplete and Expired apply to mandatory courses only
            $status = $passed ? 'Completed' : ($mandatory ? 'Incomplete' : '');
            if ($passed && $mandatory && $userAttempt['additional_status'] === 'Expired') {
                $status = 'Expired';
            }
            $external = $array['type'] === 'External';
            $materials = fetchStudyMaterials($courseId, $con);
            $id = $e($courseId);
        ?>
            <div class="col">
                <div class="course" data-status="<?= $status ?>" data-mandatory="<?= (int) $mandatory ?>" data-search="<?= $e($courseId . ' ' . $array['coursename']) ?>">
                    <div>
                        <span class="pill p-type"><?= $e($array['type']) ?></span>
                        <span class="pill p-id"><?= $id ?></span>
                        <?php if ($mandatory) : ?><span class="pill p-mandatory"><i class="bi bi-exclamation-circle"></i> Mandatory</span><?php endif; ?>
                        <?php if ($status) : ?><span class="pill p-<?= $status ?>"><?= $status ?></span><?php endif; ?>
                    </div>
                    <h5 class="fw-bold mt-1 mb-0"><?= $e($array['coursename']) ?></h5>
                    <div class="meta">
                        <span><i class="bi bi-translate"></i> <?= $e($array['language']) ?></span>
                        <span><i class="bi bi-trophy"></i> Pass: <?= $e($array['passingmarks']) ?>%</span>
                        <span><i class="bi bi-bar-chart"></i> <?= $userAttempt ? 'Your score: ' . $e($userAttempt['score_percentage']) . '%' : 'Not attempted' ?></span>
                        <?php if ($passed) : ?>
                            <span><i class="bi bi-calendar"></i> Valid until <?= date("d/m/Y", strtotime($userAttempt['valid_upto'])) ?></span>
                        <?php endif; ?>
                    </div>

                    <div class="mb-3">
                        <?php if (!empty($materials)) : ?>
                            <a class="small fw-bold link-indigo" data-bs-toggle="collapse" href="#materials-<?= $id ?>" role="button" aria-expanded="false"><i class="bi bi-book"></i> Study Materials (<?= count($materials) ?>) <i class="bi bi-chevron-down"></i></a>
                            <div class="collapse" id="materials-<?= $id ?>">
                                <ul class="list-group list-group-flush">
                                    <?php foreach ($materials as $material) : ?>
                                        <li class="list-group-item px-0"><a href="<?= $e($material['link']) ?>" target="_blank" class="text-decoration-none"><?= $e($material['material_name']) ?></a></li>
                                    <?php endforeach; ?>
                                </ul>
                            </div>
                        <?php else : ?>
                            <span class="small text-muted">No study materials available.</span>
                        <?php endif; ?>
                    </div>

                    <div class="mt-auto">
                        <a href="<?= $e($array['url']) ?>" class="btn btn-indigo w-100 launch" data-name="<?= $e($array['coursename']) ?>" data-materials="<?= !empty($materials) ? 'materials-' . $id : '' ?>">Launch course <i class="bi bi-arrow-right"></i></a>
                        <div class="d-flex justify-content-between mt-2 small">
                            <a href="#" class="link-indigo" data-bs-toggle="modal" data-bs-target="#attemptHistoryModal-<?= $id ?>">Attempt History</a>
                            <?php if ($external) : ?>
                                <a href="#" class="link-indigo" data-bs-toggle="modal" data-bs-target="#externalScoreModal-<?= $id ?>">Update Score</a>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <div class="modal fade" id="attemptHistoryModal-<?= $id ?>" tabindex="-1" aria-hidden="true">
                    <div class="modal-dialog modal-lg">
                        <div class="modal-content">
                            <div class="modal-header">
                                <h5 class="modal-title">Last 10 Attempts for Course ID: <?= $id ?></h5>
                                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                            </div>
                            <div class="modal-body">
                                <?php
                                pg_prepare($con, "fetch_attempts_$courseId", "SELECT timestamp, ROUND(f_score * 100, 2) AS score_percentage FROM wbt_status WHERE associatenumber = $1 AND courseid = $2 ORDER BY timestamp DESC LIMIT 10");
                                $attempts = pg_execute($con, "fetch_attempts_$courseId", [$associatenumber, $courseId]);
                                if ($attempts && pg_num_rows($attempts) > 0) : ?>
                                    <table class="table">
                                        <thead>
                                            <tr>
                                                <th>SL.</th>
                                                <th>Attempt Date &amp; Time (IST)</th>
                                                <th>Score (%)</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php $count = 1;
                                            while ($a = pg_fetch_assoc($attempts)) : ?>
                                                <tr>
                                                    <td><?= $count++ ?></td>
                                                    <td><?= date("d/m/Y H:i:s", strtotime($a['timestamp'])) ?></td>
                                                    <td><?= $e($a['score_percentage']) ?>%</td>
                                                </tr>
                                            <?php endwhile; ?>
                                        </tbody>
                                    </table>
                                <?php else : ?>
                                    <p class="text-muted text-center">No attempt history available.</p>
                                <?php endif; ?>
                            </div>
                            <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button></div>
                        </div>
                    </div>
                </div>

                <?php if ($external) : ?>
                    <div class="modal fade" id="externalScoreModal-<?= $id ?>" tabindex="-1" aria-hidden="true">
                        <div class="modal-dialog">
                            <div class="modal-content">
                                <div class="modal-header">
                                    <h5 class="modal-title">Update External Score for Course ID: <?= $id ?></h5>
                                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                </div>
                                <div class="modal-body">
                                    <p class="small text-muted">Completion status of External course will be updated within 24 hours after receiving the update request.</p>
                                    <form class="external-score-form" action="#" method="POST" enctype="multipart/form-data">
                                        <input type="hidden" name="course_id" value="<?= $id ?>">
                                        <div class="mb-3">
                                            <label for="completion_date-<?= $id ?>" class="form-label">Completion Date</label>
                                            <input type="date" class="form-control" id="completion_date-<?= $id ?>" name="completion_date" required>
                                        </div>
                                        <div class="mb-3">
                                            <label for="score-<?= $id ?>" class="form-label">Score (%)</label>
                                            <input type="number" class="form-control" id="score-<?= $id ?>" name="score" min="0" max="100" required>
                                        </div>
                                        <div class="mb-3">
                                            <label for="supporting_file-<?= $id ?>" class="form-label">Upload Supporting File</label>
                                            <input type="file" class="form-control" id="supporting_file-<?= $id ?>" name="supporting_file" required>
                                        </div>
                                        <button type="submit" class="btn btn-primary">Submit</button>
                                    </form>
                                </div>
                                <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button></div>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </div>

    <div id="noMatch" class="text-center text-muted py-4 d-none">No courses match. Clear the quick search or choose All.</div>
    <div class="text-center mt-4">
        <button type="button" id="loadMore" class="btn btn-outline-secondary px-4">Load more courses</button>
    </div>

    <script>
        (function() {
            const PAGE = 9;
            const cards = [...document.querySelectorAll('.course')];
            const search = document.getElementById('quickSearch');
            const buttons = [...document.querySelectorAll('#statusFilters button')];
            const more = document.getElementById('loadMore');
            let filter = 'All',
                limit = PAGE;
            const inFilter = (c, f) => f === 'All' || (f === 'Mandatory' ? c.dataset.mandatory === '1' : c.dataset.status === f);

            function apply() {
                const q = search.value.trim().toLowerCase();
                const found = cards.filter(c => inFilter(c, filter) && c.dataset.search.toLowerCase().includes(q));
                cards.forEach(c => c.parentElement.classList.add('d-none'));
                found.slice(0, limit).forEach(c => c.parentElement.classList.remove('d-none'));
                document.getElementById('noMatch').classList.toggle('d-none', found.length > 0);
                more.classList.toggle('d-none', found.length <= limit);
            }

            buttons.forEach(button => {
                const f = button.dataset.filter;
                button.querySelector('.badge').textContent = cards.filter(c => inFilter(c, f)).length;
                button.addEventListener('click', () => {
                    filter = f;
                    limit = PAGE;
                    buttons.forEach(b => b.classList.toggle('active', b === button));
                    apply();
                });
            });
            search.addEventListener('input', () => {
                limit = PAGE;
                apply();
            });
            more.addEventListener('click', () => {
                limit += PAGE;
                apply();
            });
            apply();

            // Capture on window so this runs before any site-wide external-link handler
            window.addEventListener('click', event => {
                const link = event.target.closest && event.target.closest('.launch');
                if (!link || !window.Swal) return;
                if (link.dataset.confirmed) { // second pass after confirmation: let other handlers run
                    delete link.dataset.confirmed;
                    return;
                }
                event.preventDefault();
                event.stopImmediatePropagation();
                const materials = link.dataset.materials;
                Swal.fire({
                    title: 'Start the exam?',
                    text: link.dataset.name + ': the exam will start now.' + (materials ? ' Have you gone through the study material?' : ' Do you want to continue?'),
                    icon: 'question',
                    confirmButtonText: materials ? 'Yes, start exam' : 'Start exam',
                    confirmButtonColor: '#4f46e5',
                    showDenyButton: !!materials,
                    denyButtonText: 'Not yet, show material',
                    denyButtonColor: '#6b7280',
                    showCancelButton: true
                }).then(result => {
                    if (result.isConfirmed) {
                        link.dataset.confirmed = '1';
                        link.click(); // re-click so the site's usual external link alert and navigation still happen
                    }
                    if (result.isDenied) bootstrap.Collapse.getOrCreateInstance(document.getElementById(materials), {
                        toggle: false
                    }).show();
                });
            }, true);

            document.querySelectorAll('.external-score-form').forEach(form => {
                form.addEventListener('submit', () => bootstrap.Modal.getOrCreateInstance(document.getElementById('myModal')).show());
            });
        })();
    </script>
<?php elseif ($courseid1 == null && $language1 == null) : ?>
    <div class="text-center text-muted py-4">Please enter at least one value to get the WBT details.</div>
<?php else : ?>
    <div class="text-center text-muted py-4">No record found for <?= $e("$courseid1 $language1 $type1") ?></div>
<?php endif; ?>