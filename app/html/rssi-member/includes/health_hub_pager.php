<?php
// Pager for the health hub lists. Needs $page, $pages, $total, $BEN_PER, $pageUrl.
if (($pages ?? 1) > 1):
    $fromN = ($page - 1) * $BEN_PER + 1;
    $toN = min($total, $page * $BEN_PER);
    $win = array_unique(array_filter([1, $page - 2, $page - 1, $page, $page + 1, $page + 2, $pages], fn($p) => $p >= 1 && $p <= $pages));
    sort($win);
?>
    <div class="hh-pager">
        <span>Showing <?= $fromN ?>–<?= $toN ?> of <?= number_format($total) ?></span>
        <div class="pg">
            <?php if ($page > 1): ?><a href="<?= htmlspecialchars($pageUrl($page - 1)) ?>" title="Previous"><i class="bi bi-chevron-left"></i></a><?php endif; ?>
            <?php $prev = 0; foreach ($win as $p): if ($p - $prev > 1): ?><span class="px-1">…</span><?php endif; ?>
                <?php if ($p == $page): ?><span class="cur"><?= $p ?></span><?php else: ?><a href="<?= htmlspecialchars($pageUrl($p)) ?>"><?= $p ?></a><?php endif; ?>
            <?php $prev = $p; endforeach; ?>
            <?php if ($page < $pages): ?><a href="<?= htmlspecialchars($pageUrl($page + 1)) ?>" title="Next"><i class="bi bi-chevron-right"></i></a><?php endif; ?>
        </div>
    </div>
<?php endif; ?>
