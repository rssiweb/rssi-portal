<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");

// Ensure the user is logged in
if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();
?>
<?php
// Fetch categories from the database
$query = "SELECT id, name FROM test_categories WHERE is_active=true ORDER BY name";
$result = pg_query($con, $query);

// Check for errors
if (!$result) {
    die("Error fetching categories: " . pg_last_error($con));
}

$categories = [];
$categoryNames = [];
while ($row = pg_fetch_assoc($result)) {
    $categories[] = $row;
    $categoryNames[$row['id']] = $row['name'];
}
?>
<?php
/* =====================================================================
 * Duplicate detection helpers
 * A question is a DUPLICATE only when ALL of these are identical:
 *   - category
 *   - question text   (ignoring case and extra spaces)
 *   - set of options  (ignoring case, extra spaces and option order)
 * Same text with different options, or a different category, is allowed.
 * ===================================================================== */

function h($s)
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function normText($s)
{
    $s = (string)$s;
    $t = preg_replace('/[\s\x{00A0}]+/u', ' ', $s);
    if ($t === null) {
        $t = $s;
    }
    return mb_strtolower(trim($t), 'UTF-8');
}

function optionSetKey(array $texts)
{
    $n = array_map('normText', $texts);
    sort($n, SORT_STRING);
    return json_encode($n, JSON_UNESCAPED_UNICODE);
}

/**
 * Look for an identical question (same category + text + options) already in the DB.
 * Inactive questions are included, so a deactivated question cannot be re-added.
 * To ignore inactive ones, add "AND is_active = true" to the query below.
 */
function findExistingDuplicate($con, $categoryId, $text, array $optTexts)
{
    $nText  = normText($text);
    $optKey = optionSetKey($optTexts);

    $res = pg_query_params(
        $con,
        "SELECT id, question_text, correct_option, is_active
         FROM test_questions
         WHERE category_id = $1
           AND lower(btrim(regexp_replace(question_text, '[\\s\\u00a0]+', ' ', 'g'))) = $2",
        [$categoryId, $nText]
    );
    if (!$res) {
        return null;
    }

    while ($row = pg_fetch_assoc($res)) {
        if (normText($row['question_text']) !== $nText) {
            continue;
        }
        $optRes = pg_query_params(
            $con,
            "SELECT option_key, option_text FROM test_options WHERE question_id = $1 ORDER BY option_key",
            [$row['id']]
        );
        $existing = $optRes ? pg_fetch_all($optRes) : [];
        if (!$existing) {
            $existing = [];
        }
        if (optionSetKey(array_column($existing, 'option_text')) === $optKey) {
            return [
                'id'             => (int)$row['id'],
                'is_active'      => ($row['is_active'] === 't'),
                'correct_option' => $row['correct_option'],
                'question_text'  => $row['question_text'],
                'options'        => $existing,
            ];
        }
    }
    return null;
}

/**
 * Flatten the submitted form into a list of questions (in the order the user entered them)
 * and mark each one as duplicate / not duplicate.
 */
function analyzeUpload($con, $questionSets, array $categoryNames)
{
    $items = [];
    $seen  = [];   // duplicates inside the same upload
    $si = 0;

    foreach ((array)$questionSets as $set) {
        $category = $set['category'] ?? '';
        $language = $set['language'] ?? '';
        $qi = 0;

        foreach ((array)($set['questions'] ?? []) as $question) {
            $text = (string)($question['text'] ?? '');

            // Options in entered order; remember which form number maps to which position
            $options = [];
            $posByKey = [];
            $pos = 0;
            foreach ((array)($question['options'] ?? []) as $k => $o) {
                $options[] = (string)($o['text'] ?? '');
                $posByKey[(string)$k] = $pos++;
            }
            $correctRaw = isset($question['correct']) ? (string)$question['correct'] : null;
            $correctPos = ($correctRaw !== null && isset($posByKey[$correctRaw])) ? $posByKey[$correctRaw] : null;

            $item = [
                'set'           => $si + 1,
                'q'             => $qi + 1,
                'category'      => $category,
                'category_name' => $categoryNames[$category] ?? $category,
                'language'      => $language,
                'text'          => $text,
                'options'       => $options,
                'correct_pos'   => $correctPos,
                'dup'           => null,
            ];

            $batchKey = md5($category . '|' . normText($text) . '|' . optionSetKey($options));
            if (isset($seen[$batchKey])) {
                $item['dup'] = [
                    'type'    => 'batch',
                    'ref_set' => $seen[$batchKey]['set'],
                    'ref_q'   => $seen[$batchKey]['q'],
                ];
            } else {
                $seen[$batchKey] = ['set' => $si + 1, 'q' => $qi + 1];
                $existing = findExistingDuplicate($con, $category, $text, $options);
                if ($existing) {
                    $item['dup'] = ['type' => 'existing'] + $existing;
                }
            }

            $items[] = $item;
            $qi++;
        }
        $si++;
    }
    return $items;
}

/* ---------------------------------------------------------------------
 * 1) AJAX endpoint used by the preview: only CHECKS, saves nothing
 * --------------------------------------------------------------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'check_duplicates') {
    header('Content-Type: application/json; charset=utf-8');
    $items = analyzeUpload($con, $_POST['questionSets'] ?? [], $categoryNames);
    $out = [];
    foreach ($items as $item) {
        if ($item['dup']) {
            $out[($item['set'] - 1) . '-' . ($item['q'] - 1)] = $item['dup'];
        }
    }
    echo json_encode(['duplicates' => $out], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ---------------------------------------------------------------------
 * 2) Real submit: save new questions, skip duplicates, remember a report
 * --------------------------------------------------------------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    pg_query($con, "BEGIN");

    try {
        // Serialise bulk uploads so two people cannot insert the same question at the same time
        pg_query($con, "SELECT pg_advisory_xact_lock(727001)");

        $items   = analyzeUpload($con, $_POST['questionSets'] ?? [], $categoryNames);
        $saved   = 0;
        $skipped = [];

        foreach ($items as $item) {
            if ($item['dup']) {
                $skipped[] = $item;   // not inserted
                continue;
            }
            if (count($item['options']) < 1 || $item['correct_pos'] === null) {
                throw new Exception("Set {$item['set']}, Question {$item['q']}: please select the correct option.");
            }

            $correctOptionKey = chr(65 + $item['correct_pos']); // 0 -> A, 1 -> B ...

            $result = pg_query_params(
                $con,
                "INSERT INTO test_questions (question_text, category_id, correct_option, created_by, q_language)
                 VALUES ($1, $2, $3, $4, $5) RETURNING id",
                [$item['text'], $item['category'], $correctOptionKey, $associatenumber, $item['language']]
            );
            if (!$result) {
                throw new Exception("Error inserting question: " . pg_last_error($con));
            }
            $questionId = pg_fetch_result($result, 0, 'id');

            foreach ($item['options'] as $pos => $optionText) {
                $ok = pg_query_params(
                    $con,
                    "INSERT INTO test_options (question_id, option_key, option_text) VALUES ($1, $2, $3)",
                    [$questionId, chr(65 + $pos), $optionText]
                );
                if (!$ok) {
                    throw new Exception("Error inserting option: " . pg_last_error($con));
                }
            }
            $saved++;
        }

        pg_query($con, "COMMIT");
        $_SESSION['qb_report'] = ['saved' => $saved, 'total' => count($items), 'skipped' => $skipped];
    } catch (Exception $e) {
        pg_query($con, "ROLLBACK");
        $_SESSION['qb_report'] = ['error' => $e->getMessage()];
    }

    // Post/Redirect/Get: prevents re-submission on refresh and lets us show the report
    header("Location: " . $_SERVER['REQUEST_URI']);
    exit;
}

// Read (and clear) the report from the previous submit
$report = $_SESSION['qb_report'] ?? null;
unset($_SESSION['qb_report']);

/* ---------------------------------------------------------------------
 * Small render helpers for the report
 * --------------------------------------------------------------------- */
function renderYourOptions(array $item)
{
    $html = '<ul class="list-unstyled mb-0">';
    foreach ($item['options'] as $pos => $text) {
        $isCorrect = ($item['correct_pos'] === $pos);
        $html .= '<li>' . chr(65 + $pos) . ': ' . h($text)
            . ($isCorrect ? ' <span class="text-success">(Correct)</span>' : '') . '</li>';
    }
    return $html . '</ul>';
}

function renderExistingOptions(array $dup)
{
    $html = '<ul class="list-unstyled mb-0">';
    foreach ($dup['options'] as $o) {
        $isCorrect = ($o['option_key'] === $dup['correct_option']);
        $html .= '<li>' . h($o['option_key']) . ': ' . h($o['option_text'])
            . ($isCorrect ? ' <span class="text-success">(Correct)</span>' : '') . '</li>';
    }
    return $html . '</ul>';
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <!-- Google tag (gtag.js) -->
    <script async src="https://www.googletagmanager.com/gtag/js?id=AW-11316670180"></script>
    <script>
        window.dataLayer = window.dataLayer || [];

        function gtag() {
            dataLayer.push(arguments);
        }
        gtag('js', new Date());

        gtag('config', 'AW-11316670180');
    </script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include 'includes/meta.php' ?>

    <!-- Favicons -->
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <!-- Template Main CSS File -->
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">

    <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <!-- Glow Cookies v3.0.1 -->
    <script>
        glowCookies.start('en', {
            analytics: 'G-S25QWTFJ2S',
            //facebookPixel: '',
            policyLink: 'https://www.rssi.in/disclaimer'
        });
    </script>
</head>

<body>
    <?php include 'includes/header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">

        <div class="pagetitle">
            <h1><?php echo getPageTitle(); ?></h1>
            <?php echo generateDynamicBreadcrumb(); ?>
        </div><!-- End Page Title -->

        <section class="section dashboard">
            <div class="row">

                <!-- Reports -->
                <div class="col-12">

                    <?php if ($report) : ?>
                        <!-- ===== Result of the previous submit ===== -->
                        <?php if (isset($report['error'])) : ?>
                            <div class="alert alert-danger">
                                <strong>Nothing was saved.</strong> <?php echo h($report['error']); ?>
                            </div>
                        <?php else : ?>
                            <div class="alert alert-success">
                                <strong><?php echo (int)$report['saved']; ?> of <?php echo (int)$report['total']; ?> question(s) saved.</strong>
                            </div>

                            <?php if (!empty($report['skipped'])) : ?>
                                <div class="alert alert-warning mb-3">
                                    <strong><?php echo count($report['skipped']); ?> question(s) were NOT saved because they are duplicates.</strong>
                                    Compare them below. If one is not really a duplicate, change its text or options and add it again.
                                </div>

                                <?php foreach ($report['skipped'] as $item) : ?>
                                    <div class="card border-warning mb-3">
                                        <div class="card-header bg-warning-subtle">
                                            Set <?php echo (int)$item['set']; ?>, Question <?php echo (int)$item['q']; ?>
                                            &middot; Category: <?php echo h($item['category_name']); ?>
                                            &middot; <?php echo h($item['language']); ?>
                                        </div>
                                        <div class="card-body">
                                            <div class="row">
                                                <div class="col-md-6">
                                                    <h6 class="text-muted">You submitted (not saved)</h6>
                                                    <p><?php echo nl2br(h($item['text'])); ?></p>
                                                    <?php echo renderYourOptions($item); ?>
                                                </div>
                                                <div class="col-md-6 border-start">
                                                    <?php if ($item['dup']['type'] === 'existing') : ?>
                                                        <h6 class="text-muted">
                                                            Already in question bank &middot; ID <?php echo (int)$item['dup']['id']; ?>
                                                            <span class="badge <?php echo $item['dup']['is_active'] ? 'bg-success' : 'bg-secondary'; ?>">
                                                                <?php echo $item['dup']['is_active'] ? 'Active' : 'Inactive'; ?>
                                                            </span>
                                                        </h6>
                                                        <p><?php echo nl2br(h($item['dup']['question_text'])); ?></p>
                                                        <?php echo renderExistingOptions($item['dup']); ?>
                                                    <?php else : ?>
                                                        <h6 class="text-muted">Repeated in this upload</h6>
                                                        <p class="mb-0">
                                                            Same as <strong>Set <?php echo (int)$item['dup']['ref_set']; ?>,
                                                                Question <?php echo (int)$item['dup']['ref_q']; ?></strong>
                                                            of this upload (that one was saved).
                                                        </p>
                                                    <?php endif; ?>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        <?php endif; ?>
                    <?php endif; ?>

                    <div class="card">

                        <div class="card-body">
                            <br>
                            <div class="container mt-5">
                                <form id="questionsForm" method="POST" action="#">
                                    <div id="questionSetsContainer">
                                        <!-- Dynamic Question Sets will be added here -->
                                    </div>
                                    <button type="button" class="btn btn-primary mt-3" id="addQuestionSetBtn">+ Add Question Set</button>
                                    <button type="submit" class="btn btn-success mt-3" id="saveQuestionsBtn" style="display: none;">Preview and Submit</button>
                                </form>
                            </div>
                        </div>
                    </div><!-- End Reports -->
                </div>
        </section>

    </main><!-- End #main -->

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>

    <!-- Preview Modal -->
    <div class="modal fade" id="previewModal" data-bs-backdrop="static" data-bs-keyboard="false" tabindex="-1" aria-labelledby="previewModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-scrollable modal-xl">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="previewModalLabel">Preview Questions</h5>
                </div>
                <div class="modal-body" id="previewModalBody">
                    <!-- Preview content will be dynamically inserted here -->
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" id="backAndEditButton" data-bs-dismiss="modal">Back and Edit</button>
                    <button type="button" class="btn btn-primary" id="confirmSubmitBtn">Submit</button>
                </div>
            </div>
        </div>
    </div>

    <!-- Vendor JS Files -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>

    <!-- Template Main JS File -->
    <script src="../assets_new/js/main.js"></script>

    <script>
        // Counters only ever go up, so element ids / field names never collide after removals
        let questionSetCount = 0;
        const questionCounters = {}; // setId -> last question id used
        const optionCounters = {}; // "setId-questionId" -> last option id used
        let previewRefs = []; // [setIndex][questionIndex] -> {setEl, qEl}
        const categories = <?php echo json_encode($categories); ?>;

        function esc(s) {
            return String(s).replace(/[&<>"']/g, c => ({
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '"': '&quot;',
                "'": '&#39;'
            } [c]));
        }

        function nl2br(text) {
            return text.replace(/\n/g, '<br>');
        }

        // ---------- Question sets ----------
        document.getElementById('addQuestionSetBtn').addEventListener('click', () => {
            questionSetCount++;
            questionCounters[questionSetCount] = 0;
            const categoryOptions = categories.map(category => `<option value="${category.id}">${esc(category.name)}</option>`).join('');
            const questionSetTemplate = `
            <div class="card mb-4" id="questionSet-${questionSetCount}">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <span>Question Set</span>
                    <button type="button" class="btn btn-danger btn-sm" onclick="removeQuestionSet(${questionSetCount})">Remove</button>
                </div>
                <div class="card-body">
                    <div class="mb-3">
                        <label for="category-${questionSetCount}" class="form-label">Category</label>
                        <select class="form-select" id="category-${questionSetCount}" name="questionSets[${questionSetCount}][category]" required>
                            <option value="" selected disabled>Select a category</option>
                            ${categoryOptions}
                        </select>
                    </div>
                    <div class="mb-3">
                        <label for="language-${questionSetCount}" class="form-label">Language</label>
                        <select class="form-select" id="language-${questionSetCount}" name="questionSets[${questionSetCount}][language]" required>
                            <option value="" selected disabled>Select a language</option>
                            <option>Hindi</option>
                            <option>English</option>
                        </select>
                    </div>
                    <div id="questionsContainer-${questionSetCount}">
                        <!-- Dynamic Questions will be added here -->
                    </div>
                    <button type="button" class="btn btn-secondary btn-sm mt-2" onclick="addQuestion(${questionSetCount})">+ Add Question</button>
                </div>
            </div>
        `;
            document.getElementById('questionSetsContainer').insertAdjacentHTML('beforeend', questionSetTemplate);
            addQuestion(questionSetCount); // Add the first question by default
            renumberSets();
            toggleSaveButton();
        });

        function renumberSets() {
            document.querySelectorAll('#questionSetsContainer > .card').forEach((setElement, index) => {
                const header = setElement.querySelector('.card-header span');
                if (header) header.textContent = `Question Set ${index + 1}`;
            });
        }

        function removeQuestionSet(questionSetId) {
            const setToRemove = document.getElementById(`questionSet-${questionSetId}`);
            if (setToRemove) setToRemove.remove();
            renumberSets();
            toggleSaveButton();
        }

        // ---------- Questions ----------
        function addQuestion(questionSetId) {
            toggleSaveButton();

            const questionsContainer = document.getElementById(`questionsContainer-${questionSetId}`);
            questionCounters[questionSetId] = (questionCounters[questionSetId] || 0) + 1;
            const questionId = questionCounters[questionSetId];

            const questionTemplate = `
            <div class="card mb-4" id="question-${questionSetId}-${questionId}">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <span>Question</span>
                    <button type="button" class="btn btn-danger btn-sm" onclick="removeQuestion(${questionSetId}, ${questionId})">Remove</button>
                </div>
                <div class="card-body">
                    <div class="mb-3">
                        <label for="questionText-${questionSetId}-${questionId}" class="form-label">Question Text</label>
                        <textarea class="form-control" id="questionText-${questionSetId}-${questionId}"
                                  name="questionSets[${questionSetId}][questions][${questionId}][text]"
                                  placeholder="Enter the question" required rows="3"></textarea>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Options</label>
                        <div id="optionsContainer-${questionSetId}-${questionId}">
                            <!-- Dynamic Options will be added here -->
                        </div>
                        <button type="button" class="btn btn-secondary btn-sm mt-2" onclick="addOption(${questionSetId}, ${questionId})">+ Add Option</button>
                    </div>
                </div>
            </div>
        `;
            questionsContainer.insertAdjacentHTML('beforeend', questionTemplate);
            addOption(questionSetId, questionId); // Add the first option by default
            renumberQuestions(questionSetId);
        }

        function renumberQuestions(questionSetId) {
            const container = document.getElementById(`questionsContainer-${questionSetId}`);
            if (!container) return;
            container.querySelectorAll('.card.mb-4').forEach((el, index) => {
                const header = el.querySelector('.card-header span');
                if (header) header.textContent = `Question ${index + 1}`;
            });
        }

        function removeQuestion(questionSetId, questionId) {
            const questionsContainer = document.getElementById(`questionsContainer-${questionSetId}`);
            if (!questionsContainer) return;

            if (questionsContainer.querySelectorAll('.card.mb-4').length === 1) {
                alert("A question set must have at least one question.");
                return;
            }
            const questionToRemove = document.getElementById(`question-${questionSetId}-${questionId}`);
            if (questionToRemove) questionToRemove.remove();

            renumberQuestions(questionSetId);
            toggleSaveButton();
        }

        function toggleSaveButton() {
            const hasSets = document.getElementById('questionSetsContainer').children.length > 0;
            document.getElementById('saveQuestionsBtn').style.display = hasSets ? 'inline-block' : 'none';
        }

        // ---------- Options ----------
        function addOption(questionSetId, questionId) {
            const optionContainer = document.getElementById(`optionsContainer-${questionSetId}-${questionId}`);
            const counterKey = `${questionSetId}-${questionId}`;
            optionCounters[counterKey] = (optionCounters[counterKey] || 0) + 1;
            const optionId = optionCounters[counterKey];
            const position = optionContainer.querySelectorAll('.input-group.mb-2').length + 1;

            const optionTemplate = `
            <div class="input-group mb-2" id="question-${questionSetId}-${questionId}-option-${optionId}">
                <input type="text" class="form-control" name="questionSets[${questionSetId}][questions][${questionId}][options][${optionId}][text]" placeholder="Enter option ${position}" required>
                <label class="input-group-text" style="cursor: pointer;">
                    <input style="cursor: pointer;" type="radio" name="questionSets[${questionSetId}][questions][${questionId}][correct]" value="${optionId}" required>
                </label>
                <button type="button" class="btn btn-danger btn-sm" onclick="removeOption(${questionSetId}, ${questionId}, ${optionId})">Remove</button>
            </div>
        `;
            optionContainer.insertAdjacentHTML('beforeend', optionTemplate);
        }

        function removeOption(questionSetId, questionId, optionId) {
            const optionContainer = document.getElementById(`optionsContainer-${questionSetId}-${questionId}`);
            if (!optionContainer) return;

            if (optionContainer.querySelectorAll('.input-group.mb-2').length === 1) {
                alert("A question must have at least one option.");
                return;
            }
            const optionToRemove = document.getElementById(`question-${questionSetId}-${questionId}-option-${optionId}`);
            if (optionToRemove) optionToRemove.remove();

            optionContainer.querySelectorAll('.input-group.mb-2').forEach((el, index) => {
                const input = el.querySelector('input[type="text"]');
                if (input) input.placeholder = `Enter option ${index + 1}`;
            });
        }

        // ---------- Validation + reading the form ----------
        function validateForm() {
            let isValid = true;
            const setElements = document.querySelectorAll('#questionSetsContainer > .card');

            setElements.forEach((setElement, setIndex) => {
                const questionElements = setElement.querySelectorAll('[id^="questionsContainer-"] > .card.mb-4');
                if (questionElements.length === 0) {
                    alert(`Question Set ${setIndex + 1} must have at least one question.`);
                    isValid = false;
                    return;
                }
                questionElements.forEach((questionElement, qIndex) => {
                    if (questionElement.querySelectorAll('.input-group.mb-2').length === 0) {
                        alert(`Question ${qIndex + 1} in Question Set ${setIndex + 1} must have at least one option.`);
                        isValid = false;
                    }
                });
            });
            return isValid;
        }

        function collectQuestionSets() {
            const sets = [];
            document.querySelectorAll('#questionSetsContainer > .card').forEach((setElement) => {
                const category = setElement.querySelector('select[name$="[category]"]').value;
                const language = setElement.querySelector('select[name$="[language]"]').value;
                const questions = [];

                setElement.querySelectorAll('[id^="questionsContainer-"] > .card.mb-4').forEach((questionElement) => {
                    const text = questionElement.querySelector('textarea[name$="[text]"]').value;
                    const options = [];
                    let correct = null;

                    questionElement.querySelectorAll('.input-group.mb-2').forEach((optionElement, oIndex) => {
                        const isCorrect = optionElement.querySelector('input[type="radio"]').checked;
                        options.push({
                            text: optionElement.querySelector('input[type="text"]').value,
                            isCorrect: isCorrect
                        });
                        if (isCorrect) correct = oIndex + 1;
                    });

                    questions.push({
                        text,
                        options,
                        correct,
                        qEl: questionElement
                    });
                });

                sets.push({
                    category,
                    language,
                    questions,
                    setEl: setElement
                });
            });
            return sets;
        }

        // ---------- Preview with duplicate check ----------
        const previewModalEl = document.getElementById('previewModal');

        document.getElementById('questionsForm').addEventListener('submit', function(event) {
            event.preventDefault();
            showPreview();
        });

        async function showPreview() {
            if (document.querySelectorAll('#questionSetsContainer > .card').length === 0) {
                const inst = bootstrap.Modal.getInstance(previewModalEl);
                if (inst) inst.hide();
                return;
            }
            if (!validateForm()) return;

            const sets = collectQuestionSets();
            const saveBtn = document.getElementById('saveQuestionsBtn');
            saveBtn.disabled = true;
            saveBtn.textContent = 'Checking for duplicates...';

            let dups = {};
            let checkFailed = false;
            try {
                const fd = new FormData(document.getElementById('questionsForm'));
                fd.append('action', 'check_duplicates');
                const resp = await fetch(window.location.href, {
                    method: 'POST',
                    body: fd,
                    credentials: 'same-origin'
                });
                if (!resp.ok) throw new Error('HTTP ' + resp.status);
                const json = await resp.json();
                dups = json.duplicates || {};
            } catch (err) {
                checkFailed = true; // the server still skips duplicates when you submit
            } finally {
                saveBtn.disabled = false;
                saveBtn.textContent = 'Preview and Submit';
            }

            renderPreview(sets, dups, checkFailed);
            bootstrap.Modal.getOrCreateInstance(previewModalEl).show();
        }

        function renderOptionsUser(question) {
            return question.options.map((o, i) =>
                `<div>${String.fromCharCode(65 + i)}: ${esc(o.text)} ${o.isCorrect ? '<span class="text-success">(Correct)</span>' : ''}</div>`
            ).join('');
        }

        function renderOptionsExisting(dup) {
            return dup.options.map(o =>
                `<div>${esc(o.option_key)}: ${esc(o.option_text)} ${o.option_key === dup.correct_option ? '<span class="text-success">(Correct)</span>' : ''}</div>`
            ).join('');
        }

        function renderPreview(sets, dups, checkFailed) {
            previewRefs = sets.map(s => s.questions.map(q => ({
                setEl: s.setEl,
                qEl: q.qEl
            })));

            let total = 0,
                dupCount = 0;
            let html = '';

            sets.forEach((set, si) => {
                const cat = categories.find(c => c.id == set.category);
                html += `<h5>Question Set ${si + 1}</h5>`;
                html += `<p><strong>Category:</strong> ${esc(cat ? cat.name : '')} &nbsp; <strong>Language:</strong> ${esc(set.language)}</p>`;

                set.questions.forEach((question, qi) => {
                    total++;
                    const dup = dups[`${si}-${qi}`];
                    if (dup) dupCount++;

                    html += `<div class="card mb-3 ${dup ? 'border-danger' : ''}"><div class="card-body">`;
                    html += `<h6>Question ${qi + 1}: ${nl2br(esc(question.text))}
                         ${dup ? '<span class="badge bg-danger ms-2">Duplicate - will NOT be submitted</span>' : ''}</h6>`;

                    if (!dup) {
                        html += `<div class="options-list">${renderOptionsUser(question)}</div>`;
                    } else {
                        html += `<div class="row mt-2">
                        <div class="col-md-6">
                            <div class="text-muted small mb-1">Your question</div>
                            ${renderOptionsUser(question)}
                        </div>
                        <div class="col-md-6 border-start">`;
                        if (dup.type === 'existing') {
                            html += `<div class="text-muted small mb-1">Already in question bank &middot; ID ${dup.id}
                                <span class="badge ${dup.is_active ? 'bg-success' : 'bg-secondary'}">${dup.is_active ? 'Active' : 'Inactive'}</span></div>
                                <div class="mb-1">${nl2br(esc(dup.question_text))}</div>
                                ${renderOptionsExisting(dup)}`;
                        } else {
                            html += `<div class="text-muted small mb-1">Repeated in this upload</div>
                                Same as <strong>Set ${dup.ref_set}, Question ${dup.ref_q}</strong> of this upload.`;
                        }
                        html += `</div></div>
                        <button type="button" class="btn btn-outline-danger btn-sm mt-3" onclick="removeFromUpload(${si}, ${qi})">
                            Remove this question from the upload
                        </button>`;
                    }
                    html += `</div></div>`;
                });
            });

            const newCount = total - dupCount;
            let summary = '';
            if (checkFailed) {
                summary = `<div class="alert alert-secondary">Could not check for duplicates right now. Duplicates (if any) are still skipped automatically when you submit.</div>`;
            } else if (dupCount > 0) {
                summary = `<div class="alert alert-warning"><strong>${dupCount} of ${total} question(s) are duplicates and will NOT be submitted.</strong>
                       ${newCount > 0 ? `The other ${newCount} will be submitted.` : 'Nothing new to submit.'}
                       You can remove the duplicates below, or just submit and the duplicates will be skipped.</div>`;
            } else {
                summary = `<div class="alert alert-success">No duplicates found. ${total} question(s) will be submitted.</div>`;
            }

            document.getElementById('previewModalBody').innerHTML = summary + html;

            const confirmBtn = document.getElementById('confirmSubmitBtn');
            confirmBtn.disabled = (!checkFailed && newCount === 0);
            confirmBtn.textContent = checkFailed ? 'Submit' : `Submit ${newCount} new question(s)`;
        }

        // Remove a duplicate question from the form, then refresh the preview
        function removeFromUpload(si, qi) {
            const ref = previewRefs[si] && previewRefs[si][qi];
            if (!ref) return;

            const setId = ref.setEl.id.split('-')[1];
            const questionId = ref.qEl.id.split('-')[2];
            const questionsInSet = ref.setEl.querySelectorAll('[id^="questionsContainer-"] > .card.mb-4').length;

            if (questionsInSet <= 1) {
                removeQuestionSet(setId); // last question in the set -> remove the whole set
            } else {
                removeQuestion(setId, questionId);
            }
            showPreview();
        }

        // ---------- Final submit from the modal ----------
        document.getElementById('confirmSubmitBtn').addEventListener('click', function(event) {
            event.preventDefault();

            document.getElementById('backAndEditButton').disabled = true;
            document.getElementById('confirmSubmitBtn').disabled = true;

            document.getElementById('confirmSubmitBtn').innerHTML = `
                <span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span>
                Submitting...
            `;

            // Plain form post; the server skips duplicates and shows a report afterwards
            document.getElementById('questionsForm').submit();
        });
    </script>
</body>

</html>