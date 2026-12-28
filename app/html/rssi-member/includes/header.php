<?php
require_once __DIR__ . '../../includes/functions.php';
require_once __DIR__ . '../../includes/sidebar.php';
include __DIR__ . '/theme_head.php';   // Light / Dark / System theme (only once, if meta.php has not loaded it)

// For JavaScript usage
$menuConfigForJS = json_encode(MenuConfig::getAllPages());
?>
<style>
  /* header search suggestions + theme menu (dark colours in theme-dark.css) */
  .ps-drop { position: absolute; top: calc(100% + 6px); left: 0; right: 0; min-width: 340px; z-index: 1060; background: #fff; border: 1px solid #e3e8ef; border-radius: 12px; box-shadow: 0 12px 32px rgba(15, 23, 42, .14); padding: 6px; max-height: 70vh; overflow: auto; }
  .ps-drop .hd { font-size: 11px; text-transform: uppercase; letter-spacing: .05em; color: #64748b; font-weight: 700; padding: 6px 10px 3px; }
  .ps-drop a { display: flex; gap: 10px; align-items: flex-start; padding: 7px 10px; border-radius: 8px; color: #1f2937; text-decoration: none; font-size: 14px; line-height: 1.3; }
  .ps-drop a i { color: #94a3b8; margin-top: 2px; }
  .ps-drop a.on, .ps-drop a:hover { background: #f1f5fb; }
  .ps-drop a .s { display: block; font-size: 12px; color: #64748b; }
  .ps-drop a.all { border-top: 1px solid #eef1f5; margin-top: 4px; border-radius: 0 0 8px 8px; color: #3567d6; font-weight: 600; }
  .ps-drop mark { background: transparent; color: #3567d6; font-weight: 700; padding: 0; }
  .ps-drop .none { padding: 10px; font-size: 13px; color: #64748b; }
  .theme-menu { min-width: 170px; }
  .theme-menu .dropdown-item { gap: 8px; }
  .theme-menu .tm-tick { visibility: hidden; color: #3567d6; }
  .theme-menu .dropdown-item.on .tm-tick { visibility: visible; }
  @media (max-width: 1199px) { .ps-drop { min-width: 0; } }
</style>
<!-- ======= Header ======= -->
<header id="header" class="header fixed-top d-flex align-items-center">

  <div class="d-flex align-items-center justify-content-between">
    <a href="index.php" class="logo d-flex align-items-center">
      <!-- <img src="../img/phoenix-36-logo-png-transparent.png" alt=""> -->
      <span class="d-none d-lg-block">Phoenix</span>
    </a>
    <i class="bi bi-list toggle-sidebar-btn"></i>
  </div><!-- End Logo -->

  <div class="search-bar">
    <!-- Portal search: suggestions while typing (search_api.php), Enter opens all results (search.php) -->
    <form class="search-form d-flex align-items-center position-relative" method="GET" action="search.php" role="search" autocomplete="off">
      <input type="search" name="q" id="psInput" placeholder="Search pages, how-tos, people…" title="Search the portal" aria-label="Search the portal"
        aria-autocomplete="list" aria-controls="psDrop" value="<?= htmlspecialchars((string)(basename($_SERVER['PHP_SELF']) === 'search.php' ? ($_GET['q'] ?? '') : ''), ENT_QUOTES, 'UTF-8') ?>">
      <button type="submit" title="Search"><i class="bi bi-search"></i></button>
      <div class="ps-drop" id="psDrop" role="listbox" hidden></div>
    </form>
  </div><!-- End Search Bar -->

  <nav class="header-nav ms-auto">
    <ul class="d-flex align-items-center">

      <li class="nav-item d-block d-lg-none">
        <a class="nav-link nav-icon search-bar-toggle " href="#">
          <i class="bi bi-search"></i>
        </a>
      </li><!-- End Search Icon-->

      <!-- Theme: Light / Dark / System (kept in this browser) -->
      <li class="nav-item dropdown">
        <a class="nav-link nav-icon" href="#" data-bs-toggle="dropdown" title="Theme" aria-label="Theme" id="themeBtn"><i class="bi bi-circle-half"></i></a>
        <ul class="dropdown-menu dropdown-menu-end dropdown-menu-arrow theme-menu">
          <li class="dropdown-header">Theme</li>
          <li><button type="button" class="dropdown-item d-flex align-items-center" data-theme-set="light"><i class="bi bi-sun"></i><span>Light</span><i class="bi bi-check2 ms-auto tm-tick"></i></button></li>
          <li><button type="button" class="dropdown-item d-flex align-items-center" data-theme-set="dark"><i class="bi bi-moon-stars"></i><span>Dark</span><i class="bi bi-check2 ms-auto tm-tick"></i></button></li>
          <li><button type="button" class="dropdown-item d-flex align-items-center" data-theme-set="system"><i class="bi bi-circle-half"></i><span>System</span><i class="bi bi-check2 ms-auto tm-tick"></i></button></li>
        </ul>
      </li>

      <?php include __DIR__ . '/../pending_tasks_widget.php'; // Bell: pending tasks (see pending_tasks_sources.php) ?>

      <li class="nav-item dropdown pe-3">

        <a class="nav-link nav-profile d-flex align-items-center pe-0" href="#" data-bs-toggle="dropdown">
          <img src="<?php echo $photo ?>" alt="Profile" class="rounded-circle" width="30" height="30">
          <span class="d-none d-md-block dropdown-toggle ps-2"><?php echo $fullname ?></span>
        </a><!-- End Profile Iamge Icon -->

        <ul class="dropdown-menu dropdown-menu-end dropdown-menu-arrow profile">
          <li class="dropdown-header">
            <h6><?php echo $fullname ?></h6>
            <span>
              Role : <?php echo $role ?>
              <?php if (count($active_roles) > 1) { ?>
                <a href="#" data-bs-toggle="modal" data-bs-target="#switchRoleModal" class="ms-2">
                  <i class="bi bi-arrow-repeat text-muted" title="Switch to another role"></i>
                </a>
              <?php } ?>
            </span>
          </li>
          <li>
            <hr class="dropdown-divider">
          </li>

          <li>
            <a class="dropdown-item d-flex align-items-center" href="hrms.php">
              <i class="bi bi-person"></i>
              <span>My Profile</span>
            </a>
          </li>
          <li>
            <hr class="dropdown-divider">
          </li>

          <li>
            <a class="dropdown-item d-flex align-items-center" href="resetpassword.php">
              <i class="bi bi-gear"></i>
              <span>Reset Password</span>
            </a>
          </li>
          <li>
            <hr class="dropdown-divider">
          </li>
          <li>
            <a class="dropdown-item d-flex align-items-center" href="setup_2fa.php">
              <i class="bi bi-person-lock"></i>
              <span>Enable 2FA</span>
            </a>
          </li>
          <hr class="dropdown-divider">
          <li>
            <a class="dropdown-item d-flex align-items-center" href="#">
              <i class="bi bi-question-circle"></i>
              <span>Need Help?</span>
            </a>
          </li>
          <li>
            <hr class="dropdown-divider">
          </li>

          <li>
            <a class="dropdown-item d-flex align-items-center" href="logout.php">
              <i class="bi bi-box-arrow-right"></i>
              <span>Sign Out</span>
            </a>
          </li>

        </ul><!-- End Profile Dropdown Items -->
      </li><!-- End Profile Nav -->

    </ul>
  </nav><!-- End Icons Navigation -->

</header><!-- End Header -->

<!-- Switch Role Modal -->
<div class="modal fade" id="switchRoleModal" tabindex="-1">
  <div class="modal-dialog">
    <form id="switchRoleForm" class="modal-content" method="POST" action="switch_role.php">
      <div class="modal-header">
        <h5 class="modal-title">Switch Role</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>

      <div class="modal-body">
        <label class="form-label">Select a Role</label>
        <select name="new_role" id="roleDropdown" class="form-select" required>
          <option value="">Loading...</option>
        </select>
      </div>

      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
        <button id="updateBtn" class="btn btn-primary" type="submit" disabled>
          <span class="button-text">Update Role</span>
          <span class="spinner-border spinner-border-sm d-none" role="status"></span>
        </button>
      </div>
    </form>
  </div>
</div>

<!-- ======= Sidebar ======= -->
<aside id="sidebar" class="sidebar">
  <?php generateSidebarMenu(); ?>
</aside><!-- End Sidebar-->

<script>
  // ==================== MENU ACTIVATION ====================
  document.addEventListener('DOMContentLoaded', function() {
    const currentPage = window.location.pathname.split('/').pop();

    // Get menu configuration from PHP
    const menuConfig = <?php echo json_encode(MenuConfig::getAllPages()); ?>;

    // Find current page info
    let pageInfo = menuConfig[currentPage] || {};

    // If page not found directly, check if it's in a group
    if (!pageInfo.title) {
      for (const [page, info] of Object.entries(menuConfig)) {
        if (info.group_pages && info.group_pages.includes(currentPage)) {
          pageInfo = info;
          break;
        }
      }
    }

    // Activate sidebar based on PHP data
    if (pageInfo.sidebar_id) {
      document.getElementById(pageInfo.sidebar_id)?.classList.add('show');
      document.getElementById(pageInfo.link_id)?.classList.add('active');
    }

    // Remove collapsed class for top-level pages
    if (pageInfo.remove_collapsed && pageInfo.link_id) {
      document.getElementById(pageInfo.link_id)?.classList.remove('collapsed');
    }
  });

  // ==================== SWITCH ROLE MODAL ====================
  document.getElementById('switchRoleModal')?.addEventListener('show.bs.modal', function() {
    const dropdown = document.getElementById('roleDropdown');
    const updateBtn = document.getElementById('updateBtn');

    dropdown.innerHTML = "<option value=''>Loading...</option>";
    updateBtn.disabled = true;

    fetch('fetch_roles.php')
      .then(response => response.json())
      .then(data => {
        dropdown.innerHTML = "";

        if (!data.current_role) {
          const defaultOption = document.createElement("option");
          defaultOption.value = "";
          defaultOption.textContent = "Select Role";
          dropdown.appendChild(defaultOption);
        }

        data.roles.forEach(role => {
          const option = document.createElement("option");
          option.value = role.id;
          option.textContent = role.role_name;

          if (role.role_name === data.current_role) {
            option.selected = true;
          }

          dropdown.appendChild(option);
        });

        updateBtn.disabled = false;
      })
      .catch(err => {
        dropdown.innerHTML = "<option>Error loading roles</option>";
        updateBtn.disabled = true;
        console.error("Error fetching roles:", err);
      });
  });

  // ==================== SWITCH ROLE FORM ====================
  document.getElementById("switchRoleForm")?.addEventListener("submit", function(e) {
    e.preventDefault();

    const updateBtn = document.getElementById("updateBtn");
    const buttonText = updateBtn.querySelector(".button-text");
    const spinner = updateBtn.querySelector(".spinner-border");

    updateBtn.disabled = true;
    buttonText.textContent = "Updating...";
    spinner.classList.remove("d-none");

    const formData = new FormData(this);

    fetch("switch_role.php", {
        method: "POST",
        body: formData
      })
      .then(r => r.json())
      .then(res => {
        alert(res.message);
        if (res.status === "success") {
          location.reload();
        }
      })
      .catch(() => {
        alert("Something went wrong!");
      })
      .finally(() => {
        updateBtn.disabled = false;
        buttonText.textContent = "Update Role";
        spinner.classList.add("d-none");
      });
  });

  // ==================== EXTERNAL LINK CONFIRMATION ====================
  document.addEventListener("click", function(e) {
    const link = e.target.closest("a");
    if (!link) return;

    const currentDomain = window.location.hostname;

    try {
      const linkUrl = new URL(link.href, window.location.origin);

      if (link.href.startsWith("javascript:")) return;

      if (linkUrl.hostname && linkUrl.hostname !== currentDomain) {
        e.preventDefault();

        const confirmLeave = confirm(
          "You are being redirected to an external website. Do you want to continue?"
        );

        if (confirmLeave) {
          window.open(link.href, "_blank");
        }
      }
    } catch (err) {}
  });

  // ==================== THEME: Light / Dark / System ====================
  (function() {
    const root = document.documentElement, mq = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;
    const icon = { light: 'bi-sun', dark: 'bi-moon-stars', system: 'bi-circle-half' };
    const choice = () => { try { return localStorage.getItem('rssi-theme') || 'system'; } catch (e) { return 'system'; } };
    const apply = c => {
      const dark = c === 'dark' || (c === 'system' && mq && mq.matches);
      root.setAttribute('data-theme', dark ? 'dark' : 'light');
      root.setAttribute('data-bs-theme', dark ? 'dark' : 'light');
      root.setAttribute('data-theme-choice', c);
      const b = document.querySelector('#themeBtn i'); if (b) b.className = 'bi ' + icon[c];
      document.querySelectorAll('[data-theme-set]').forEach(x => x.classList.toggle('on', x.dataset.themeSet === c));
    };
    document.addEventListener('DOMContentLoaded', () => {
      apply(choice());
      document.querySelectorAll('[data-theme-set]').forEach(x => x.addEventListener('click', () => {
        try { localStorage.setItem('rssi-theme', x.dataset.themeSet); } catch (e) {}
        apply(x.dataset.themeSet);
      }));
    });
    if (mq) (mq.addEventListener ? mq.addEventListener('change', () => choice() === 'system' && apply('system')) : mq.addListener(() => choice() === 'system' && apply('system')));
  })();

  // ==================== SEARCH: suggestions while typing, Enter = all results ====================
  document.addEventListener('DOMContentLoaded', function() {
    const input = document.getElementById('psInput'), drop = document.getElementById('psDrop');
    if (!input || !drop) return;
    const form = input.form;
    const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    let timer = null, seq = 0, items = [], active = -1;
    const close = () => { drop.hidden = true; active = -1; input.setAttribute('aria-expanded', 'false'); };
    const mark = () => items.forEach((a, i) => a.classList.toggle('on', i === active));
    const render = (q, j) => {
      let html = '';
      if (j.pages.length) {
        html += '<div class="hd">Pages</div>' + j.pages.map(p => `<a href="${esc(p.url)}" role="option"><i class="bi bi-file-earmark-text"></i><span class="t">${p.title_html}<span class="s">${esc(p.section || '')}${p.from ? ' · opened from ' + esc(p.from) : ''}</span></span></a>`).join('');
      }
      if (j.records.length) {
        html += '<div class="hd">Records</div>' + j.records.map(r => `<a href="${esc(r.url || ('search.php?tab=records&q=' + encodeURIComponent(q)))}" role="option"><i class="bi ${esc(r.icon)}"></i><span class="t">${esc(r.name)} <span class="s">${esc(r.kind)} · ${esc(r.id)}${r.sub ? ' · ' + esc(r.sub) : ''}</span></span></a>`).join('');
      }
      if (!html) html = '<div class="none">No quick match – press Enter to search everything.</div>';
      html += `<a href="search.php?q=${encodeURIComponent(q)}" class="all" role="option"><i class="bi bi-search"></i><span class="t">See all results for “${esc(q)}”</span></a>`;
      drop.innerHTML = html;
      items = [...drop.querySelectorAll('a')]; active = -1;
      drop.hidden = false; input.setAttribute('aria-expanded', 'true');
    };
    input.addEventListener('input', () => {
      clearTimeout(timer);
      const q = input.value.trim();
      if (q.length < 2) { close(); return; }
      timer = setTimeout(() => {
        const my = ++seq;
        drop.hidden = false;
        if (!items.length) drop.innerHTML = '<div class="none"><span class="spinner-border spinner-border-sm me-2"></span>Searching…</div>';
        fetch('search_api.php?q=' + encodeURIComponent(q), { credentials: 'same-origin' })
          .then(r => r.json()).then(j => { if (my === seq && j.ok) render(q, j); })
          .catch(() => { if (my === seq) drop.innerHTML = '<div class="none">Could not load suggestions – press Enter to search.</div>'; });
      }, 220);
    });
    input.addEventListener('keydown', e => {
      if (drop.hidden || !items.length) return;
      if (e.key === 'ArrowDown') { e.preventDefault(); active = (active + 1) % items.length; mark(); }
      else if (e.key === 'ArrowUp') { e.preventDefault(); active = (active - 1 + items.length) % items.length; mark(); }
      else if (e.key === 'Enter' && active >= 0) { e.preventDefault(); location.href = items[active].href; }
      else if (e.key === 'Escape') close();
    });
    form.addEventListener('submit', e => { if (!input.value.trim()) e.preventDefault(); });
    document.addEventListener('click', e => { if (!form.contains(e.target)) close(); });
    input.addEventListener('focus', () => { if (items.length && input.value.trim().length >= 2) drop.hidden = false; });
  });
</script>
<?php include __DIR__ . '/../chatbot_widget.php'; // Portal assistant (chat button); switch on/off in chatbot_config.php ?>
