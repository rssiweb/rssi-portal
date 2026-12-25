<?php
require_once __DIR__ . '/includes/sp_core.php';
require_once __DIR__ . '/includes/sp_data.php';
sp_start('certificates');
$s = $SP['student'];
$certs = spd_certificates($con, (string)$s['student_id']);
$gems = array_sum(array_map(fn($c) => (float)($c['gems'] ?? 0), $certs));
$file = function (array $c): string {
    foreach (['certificate_url', 'pdf_certificate'] as $k) if (!empty($c[$k]) && preg_match('~^https?://~', (string)$c[$k])) return (string)$c[$k];
    return '';
};

sp_header('Certificates and gems', 'certificates');
?>
<style>
    .ct-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(260px, 1fr)); gap: 14px; }
    .ct { border: 1px solid var(--rm-line); border-radius: var(--rm-radius); padding: 16px; background: #fff; display: flex; flex-direction: column; gap: 6px; }
    .ct .badge-ic { width: 42px; height: 42px; border-radius: 12px; background: #fff4d6; color: #b7791f; display: flex; align-items: center; justify-content: center; font-size: 1.3rem; }
    .ct b { font-size: 1rem; }
    .ct small { color: var(--rm-sub); }
    .ct .gem { color: #7c3aed; font-weight: 700; }
</style>
<div class="sp-title mb-3">
    <h1>Certificates and gems</h1>
    <p>Awards you have received at RSSI. Each certificate can carry gems.</p>
</div>
<div class="row g-3 mb-3">
    <div class="col-md-4"><div class="sp-stat"><div class="k">Certificates</div><div class="v"><?php echo count($certs); ?></div></div></div>
    <div class="col-md-4"><div class="sp-stat"><div class="k">Gems earned</div><div class="v" style="color:#7c3aed"><i class="bi bi-gem"></i> <?php echo rtrim(rtrim(number_format($gems, 2), '0'), '.'); ?></div></div></div>
</div>
<div class="card">
    <div class="card-body pt-4">
        <?php if (!$certs): ?>
            <div class="text-center py-4">
                <i class="bi bi-award" style="font-size:40px;color:var(--rm-sub)"></i>
                <p class="mt-2 mb-0 text-muted">No certificates yet. Keep learning, taking part and helping others, and they will come!</p>
            </div>
        <?php else: ?>
            <div class="ct-grid">
                <?php foreach ($certs as $c): $url = $file($c); ?>
                    <div class="ct">
                        <div class="d-flex gap-2 align-items-center"><span class="badge-ic"><i class="bi bi-award-fill"></i></span>
                            <div><b><?php echo sp_e($c['badge_name'] ?: 'Certificate'); ?></b><small class="d-block"><?php echo sp_e(sp_date($c['issuedon'] ?? '')); ?></small></div>
                        </div>
                        <?php if (!empty($c['comment'])): ?><div class="small"><?php echo sp_e($c['comment']); ?></div><?php endif; ?>
                        <small>No. <?php echo sp_e($c['certificate_no']); ?><?php $by = $c['issuedby'] ?? $c['nominatedby'] ?? ''; echo $by ? ' · Nominated by ' . sp_e($by) : ''; ?></small>
                        <div class="d-flex justify-content-between align-items-center mt-1">
                            <span class="gem"><?php echo (float)($c['gems'] ?? 0) > 0 ? '<i class="bi bi-gem"></i> ' . rtrim(rtrim(number_format((float)$c['gems'], 2), '0'), '.') . ' gems' : ''; ?></span>
                            <?php if ($url): ?><a class="btn btn-sm btn-outline-primary" href="<?php echo sp_e($url); ?>" target="_blank" rel="noopener"><i class="bi bi-file-earmark-pdf"></i> View</a><?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</div>
<?php
sp_footer();
