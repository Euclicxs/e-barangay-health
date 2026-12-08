// Navigation Active State Handler + stable sidebar behavior
(function() {
  const currentPage = (window.location.pathname.split('/').pop() || '').toLowerCase();
  const sidebar = document.querySelector('.sidebar');

  // Restore sidebar scroll so it feels static across page navigations.
  if (sidebar) {
    const key = 'ebh.sidebar.scrollTop';
    const saved = sessionStorage.getItem(key);
    if (saved !== null) sidebar.scrollTop = parseInt(saved, 10) || 0;
    const persist = () => { try { sessionStorage.setItem(key, String(sidebar.scrollTop)); } catch (e) {} };
    sidebar.addEventListener('scroll', persist, { passive: true });
    window.addEventListener('beforeunload', persist);
    document.querySelectorAll('.sidebar a[href]').forEach((a) => a.addEventListener('click', persist));
  }

  function setActiveByPage(page) {
    const p = (page || currentPage || '').toLowerCase();
    document.querySelectorAll('.menu-list li').forEach(item => item.classList.remove('active'));
    if (!p) return;
    document.querySelectorAll('.menu-list a[href]').forEach(link => {
      const href = (link.getAttribute('href') || '').split('#')[0].split('?')[0].toLowerCase();
      if (href === p) {
        const li = link.closest('li');
        if (li) li.classList.add('active');
      }
    });
  }

  function bindLinkScroll(nav) {
    nav.querySelectorAll('a[href]').forEach((a) => a.addEventListener('click', () => {
      try { sessionStorage.setItem('ebh.sidebar.scrollTop', String(nav.scrollTop)); } catch (e) {}
    }));
  }

  // Shared pages (Community Services / Vaccine Inventory) can be opened by both
  // Admin and BHW. The sidebar is swapped ONLY from the server-verified role
  // (page scripts call applyRoleSidebar after /auth/me) -- never from a stored
  // hint, which could be stale from a previous user's session in the same tab.
  // The swap is reversible: a verified non-admin always gets the BHW menu back.
  let bhwMenuHtml = null;
  let adminMenuApplied = false;
  window.applyRoleSidebar = function(role) {
    const page = currentPage;
    const isShared = page === 'community-services.html' || page === 'vaccine-inventory.html';
    const nav = sidebar ? sidebar : document.querySelector('.sidebar');
    if (!nav || !isShared) { setActiveByPage(page); return; }

    const isAdmin = String(role || '').toLowerCase() === 'admin';
    if (!bhwMenuHtml) {
      bhwMenuHtml = Array.from(nav.querySelectorAll('.menu-section')).map((m) => m.outerHTML).join('');
    }
    const footer = nav.querySelector('.sidebar-footer');

    if (isAdmin && !adminMenuApplied) {
      const menusHtml = `
      <div class="menu-section">
        <span class="menu-title">ADMIN MENU</span>
        <ul class="menu-list">
          <li><a href="admin.html"><i class="fa-solid fa-user-shield"></i><span>User Management</span></a></li>
          <li><a href="admin.html#login-history"><i class="fa-solid fa-clock-rotate-left"></i><span>Login History</span></a></li>
          <li><a href="admin.html#audit-trail"><i class="fa-solid fa-shield-halved"></i><span>Audit Trail</span></a></li>
        </ul>
      </div>
      <div class="menu-section">
        <span class="menu-title">DATA MANAGEMENT</span>
        <ul class="menu-list">
          <li><a href="admin.html#purok-masterlist"><i class="fa-solid fa-clipboard-list"></i><span>Purok Masterlists</span></a></li>
          <li><a href="admin.html#data-analytics"><i class="fa-solid fa-chart-line"></i><span>Reports</span></a></li>
          <li><a href="admin.html#animal-bite"><i class="fa-solid fa-paw"></i><span>Animal Bite &amp; Referral</span></a></li>
          <li><a href="community-services.html"><i class="fa-solid fa-hand-holding-medical"></i><span>Community Services</span></a></li>
          <li><a href="vaccine-inventory.html"><i class="fa-solid fa-syringe"></i><span>Vaccine Inventory</span></a></li>
        </ul>
      </div>`;
      nav.querySelectorAll('.menu-section').forEach((m) => m.remove());
      if (footer) footer.insertAdjacentHTML('beforebegin', menusHtml);
      else nav.insertAdjacentHTML('beforeend', menusHtml);
      adminMenuApplied = true;
      bindLinkScroll(nav);
    } else if (!isAdmin && adminMenuApplied) {
      // Verified BHW (or unknown role): restore the BHW menu immediately.
      nav.querySelectorAll('.menu-section').forEach((m) => m.remove());
      if (footer) footer.insertAdjacentHTML('beforebegin', bhwMenuHtml);
      else nav.insertAdjacentHTML('beforeend', bhwMenuHtml);
      adminMenuApplied = false;
      bindLinkScroll(nav);
    }
    setActiveByPage(page);
  };

  // Default: set active by filename. Role-correct sidebar for shared pages is
  // applied by the page script once the session role is verified server-side.
  setActiveByPage(currentPage);
})();
