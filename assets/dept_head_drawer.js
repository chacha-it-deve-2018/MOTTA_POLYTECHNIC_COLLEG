(function () {
  var BP = 860;
  function isMobile() { return window.innerWidth <= BP; }

  function ready(fn) {
    if (document.readyState !== "loading") fn();
    else document.addEventListener("DOMContentLoaded", fn);
  }

  ready(function () {
    var body = document.body;
    var sidebar = document.querySelector(".dh-sidebar");
    var layout = document.querySelector(".dh-layout");
    var topbar = document.querySelector(".dh-topbar");
    if (!sidebar || !topbar) return;

    var btn = document.getElementById("mpDhHamburgerBtn");
    if (!btn) {
      btn = document.createElement("button");
      btn.type = "button";
      btn.id = "mpDhHamburgerBtn";
      btn.setAttribute("aria-label", "Toggle menu");
      btn.innerHTML = "&#9776;";
      topbar.insertBefore(btn, topbar.firstChild);
    }

    var bd = document.querySelector(".dh-backdrop");
    if (!bd) {
      bd = document.createElement("div");
      bd.className = "dh-backdrop";
      body.appendChild(bd);
    }

    var collapsed = false;

    function applyDesktop() {
      sidebar.style.display = collapsed ? "none" : "";
      if (layout) layout.style.gridTemplateColumns = collapsed ? "1fr" : "";
    }
    function clearDesktop() {
      sidebar.style.display = "";
      if (layout) layout.style.gridTemplateColumns = "";
    }
    function closeDrawer() { body.classList.remove("dh-drawer-open"); }

    // Capture phase on window: runs before any older handler and blocks them for the hamburger
    window.addEventListener("click", function (e) {
      var t = e.target;
      if (t && t.closest && t.closest("#mpDhHamburgerBtn")) {
        e.preventDefault();
        e.stopImmediatePropagation();
        if (isMobile()) {
          body.classList.toggle("dh-drawer-open");
        } else {
          collapsed = !collapsed;
          applyDesktop();
        }
        return;
      }
      if (t === bd) closeDrawer();
    }, true);

    sidebar.addEventListener("click", function (e) {
      if (!isMobile()) return;
      var item = e.target.closest(".dh-menu-item, .dh-sub-btn, a");
      if (!item) return;
      var oc = item.getAttribute("onclick") || "";
      if (oc.indexOf("toggleResultSub") !== -1) return;
      setTimeout(closeDrawer, 150);
    });

    window.addEventListener("resize", function () {
      if (isMobile()) { clearDesktop(); }
      else { closeDrawer(); applyDesktop(); }
    });

    document.addEventListener("keydown", function (e) {
      if (e.key === "Escape") closeDrawer();
    });
  });
})();
