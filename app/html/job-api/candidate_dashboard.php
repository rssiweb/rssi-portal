<?php
require_once __DIR__ . "/../../bootstrap.php";
require_once __DIR__ . "/candidate_auth.php";

$seeker = require_candidate();
$success = ''; $errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $name  = trim($_POST['name'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $dob   = $_POST['dob'] ?? '';
    $edu   = $_POST['education'] ?? '';
    $skills= trim($_POST['skills'] ?? '');
    $prefs = trim($_POST['preferences'] ?? '');
    $addr  = trim($_POST['address'] ?? '');

    if ($name === '')      $errors[] = 'Name required.';
    if ($dob === '')       $errors[] = 'DOB required.';
    if ($edu === '')       $errors[] = 'Education required.';
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'Invalid email.';

    // Optional resume replace
    $resume = $seeker['resume'];
    if (empty($errors) && !empty($_FILES['resume']['name']) && $_FILES['resume']['error'] === UPLOAD_ERR_OK) {
        $f = $_FILES['resume'];
        if ($f['size'] > 5*1024*1024) $errors[] = 'Resume <5MB.';
        elseif (strtolower(pathinfo($f['name'], PATHINFO_EXTENSION)) !== 'pdf') $errors[] = 'Resume must be PDF.';
        else {
            require_once __DIR__ . "/util/drive.php";
            $fname = 'resume_' . time() . '_' . substr($seeker['contact'],-4) . '_' .
                     preg_replace('/[^A-Za-z0-9_-]/','_', pathinfo($f['name'], PATHINFO_FILENAME));
            $new = uploadeToDrive($f, '18uRvl5MibzbL2FBa9X9mmXqydsqbVQad', $fname);
            if ($new) $resume = $new;
            else $errors[] = 'Resume upload failed.';
        }
    }

    if (empty($errors)) {
        pg_query_params($con,
            "UPDATE job_seeker_data
                SET name=$1, dob=$2, email=$3, education=$4, skills=$5,
                    preferences=$6, address1=$7, resume=$8, updated_at=NOW()
              WHERE id=$9",
            [$name,$dob,$email?:null,$edu,$skills,$prefs,$addr,$resume,$seeker['id']]);
        $success = 'Profile updated.';
        $r = pg_query_params($con,"SELECT * FROM job_seeker_data WHERE id=$1",[$seeker['id']]);
        $seeker = pg_fetch_assoc($r);
    }
}

$eduRows = pg_query($con,"SELECT id,name FROM education_levels ORDER BY rank NULLS LAST, id");
$eduList = $eduRows ? pg_fetch_all($eduRows) : [];
?>
<!DOCTYPE html>
<html lang="en"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>My Profile &ndash; RSSI Talent Pool</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
</head><body class="bg-light">
<div class="container py-5" style="max-width:760px">

<div class="d-flex justify-content-between mb-4">
  <h3 class="mb-0">My Profile</h3>
  <a href="candidate_logout.php" class="btn btn-outline-secondary btn-sm">Log out</a>
</div>

<?php if ($success): ?><div class="alert alert-success"><?=h($success)?></div><?php endif; ?>
<?php if ($errors): ?><div class="alert alert-danger"><ul class="mb-0">
  <?php foreach ($errors as $e): ?><li><?=h($e)?></li><?php endforeach; ?>
</ul></div><?php endif; ?>

<form method="post" enctype="multipart/form-data" class="card card-body">
  <?= csrf_field() ?>

  <div class="row">
    <div class="col-md-6 mb-3">
      <label class="form-label">Name</label>
      <input name="name" class="form-control" required value="<?=h($seeker['name'])?>">
    </div>
    <div class="col-md-3 mb-3">
      <label class="form-label">DOB</label>
      <input type="date" name="dob" class="form-control" required value="<?=h($seeker['dob'])?>">
    </div>
    <div class="col-md-3 mb-3">
      <label class="form-label">Mobile</label>
      <input class="form-control" value="<?=h($seeker['contact'])?>" disabled>
      <small class="text-muted">Contact support to change.</small>
    </div>
  </div>

  <div class="row">
    <div class="col-md-6 mb-3">
      <label class="form-label">Email (optional)</label>
      <input type="email" name="email" class="form-control" value="<?=h($seeker['email']??'')?>">
    </div>
    <div class="col-md-6 mb-3">
      <label class="form-label">Education</label>
      <select name="education" class="form-select" required>
        <?php foreach ($eduList as $e): ?>
          <option value="<?=(int)$e['id']?>" <?=($seeker['education']==$e['id']?'selected':'')?>>
            <?=h($e['name'])?>
          </option>
        <?php endforeach; ?>
      </select>
    </div>
  </div>

  <div class="row">
    <div class="col-md-6 mb-3">
      <label class="form-label">Skills</label>
      <input name="skills" class="form-control" value="<?=h($seeker['skills']??'')?>">
    </div>
    <div class="col-md-6 mb-3">
      <label class="form-label">Preferences</label>
      <input name="preferences" class="form-control" value="<?=h($seeker['preferences']??'')?>">
    </div>
  </div>

  <div class="mb-3">
    <label class="form-label">Address</label>
    <textarea name="address" rows="3" class="form-control"><?=h($seeker['address1']??'')?></textarea>
  </div>

  <div class="mb-3">
    <label class="form-label">Resume</label>
    <?php if (!empty($seeker['resume'])): ?>
      <div class="mb-2"><a href="<?=h($seeker['resume'])?>" target="_blank">
        <i class="bi bi-file-earmark-pdf"></i> View current resume</a></div>
    <?php endif; ?>
    <input type="file" name="resume" accept="application/pdf" class="form-control">
    <small class="text-muted">PDF, ≤5MB. Leave blank to keep current file.</small>
  </div>

  <div class="d-flex gap-2">
    <button class="btn btn-primary"><i class="bi bi-save"></i> Save Changes</button>
    <a href="candidate_change_password.php" class="btn btn-outline-secondary">
      Change Password</a>
  </div>
</form>
</div></body></html>