<script src="{{ admin_asset('assets/libs/bootstrap/bootstrap.min.js') }}"></script>
<script src="{{ admin_asset('assets/libs/simplebar/simplebar.min.js') }}"></script>
<script src="{{ admin_asset('assets/libs/node-waves/node-waves.min.js') }}"></script>
<script src="{{ admin_asset('assets/libs/feather-icons/feather-icons.min.js') }}"></script>
<script src="{{ admin_asset('assets/js/pages/plugins/lord-icon-2.1.0.min.js') }}"></script>
<script src="{{ admin_asset('assets/js/plugins.min.js') }}?v=20260817-plugins2"></script>
<script>
/* Legacy "Search" section titles → Rambhiya "Filters" */
document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('.card-header .card-title, .card-header h4, .card-header h5, .card-header h6').forEach(function (el) {
        if ((el.textContent || '').trim() === 'Search') {
            el.textContent = 'Filters';
        }
    });
});
</script>
@yield('script')
@yield('script-bottom')
@unless(!empty($disableAppJs))
<script src="{{ admin_asset('assets/js/app.min.js') }}"></script>
<script>
/* After page app.min.js: keep horizontal top menu intact */
(function () {
    function unwrapNavbarSimpleBar() {
        var nav = document.getElementById('navbar-nav');
        if (!nav) return;
        nav.removeAttribute('data-simplebar');
        var inst = window.SimpleBar && SimpleBar.instances && SimpleBar.instances.get(nav);
        if (inst && typeof inst.unMount === 'function') {
            try { inst.unMount(); } catch (e) {}
            return;
        }
        if (!nav.querySelector(':scope > .simplebar-wrapper')) return;
        var content = nav.querySelector('.simplebar-wrapper .simplebar-content');
        if (!content) return;
        var items = Array.prototype.slice.call(content.children);
        Array.prototype.slice.call(nav.children).forEach(function (child) {
            if (child.classList && (
                child.classList.contains('simplebar-wrapper') ||
                child.classList.contains('simplebar-track') ||
                child.classList.contains('simplebar-placeholder') ||
                child.classList.contains('simplebar-height-auto-observer-wrapper')
            )) {
                nav.removeChild(child);
            }
        });
        items.forEach(function (item) { nav.appendChild(item); });
    }
    function flattenMoreMenu() {
        var more = document.getElementById('sidebarMore');
        var nav = document.getElementById('navbar-nav');
        if (!more || !nav) return;
        var list = more.querySelector('ul');
        var moreItem = more.closest('li.nav-item');
        if (list) {
            Array.prototype.slice.call(list.children).forEach(function (item) {
                nav.appendChild(item);
            });
        }
        if (moreItem) {
            moreItem.remove();
        }
    }
    function unmountSimpleBar(el) {
        if (!el) return;
        el.removeAttribute('data-simplebar');
        var inst = window.SimpleBar && SimpleBar.instances && SimpleBar.instances.get(el);
        if (inst && typeof inst.unMount === 'function') {
            try { inst.unMount(); } catch (e) {}
        }
    }
    function syncHMenuOffset() {
        var topbar = document.getElementById('page-topbar');
        var menu = document.querySelector('.app-menu.navbar-menu');
        if (!menu) return;
        var th = topbar ? Math.round(topbar.getBoundingClientRect().height) : 56;
        if (th < 48) th = 56;
        menu.style.setProperty('margin-top', th + 'px', 'important');
        document.documentElement.style.setProperty('--np-topbar-h', th + 'px');
        document.documentElement.style.setProperty('--np-hmenu-h', menu.offsetHeight + 'px');
    }
    function markActiveMenu() {
        var path = (location.pathname || '').replace(/\/+$/, '');
        document.querySelectorAll('#navbar-nav a.nav-link[href]').forEach(function (a) {
            var href = a.getAttribute('href') || '';
            if (!href || href.charAt(0) === '#' || href.indexOf('javascript:') === 0) return;
            try {
                var p = new URL(href, location.origin).pathname.replace(/\/+$/, '');
                if (!p || p === '/admin') return;
                if (path === p || path.indexOf(p + '/') === 0) {
                    a.classList.add('active');
                    var item = a.closest('#navbar-nav > .nav-item');
                    if (item) {
                        var top = item.querySelector(':scope > a.menu-link');
                        if (top) top.classList.add('active');
                    }
                }
            } catch (e) {}
        });
    }
    function setupHorizontalMenus() {
        if (document.documentElement.getAttribute('data-layout') !== 'horizontal') return;
        unmountSimpleBar(document.getElementById('scrollbar'));
        unmountSimpleBar(document.getElementById('navbar-nav'));
        syncHMenuOffset();
        markActiveMenu();
        if (window.innerWidth < 1025) return;
        document.querySelectorAll('#navbar-nav > .nav-item > a.menu-link[data-bs-toggle="collapse"]').forEach(function (link) {
            if (link.dataset.hmenuBound) return;
            link.dataset.hmenuBound = '1';
            link.addEventListener('click', function (e) {
                e.preventDefault();
                e.stopPropagation();
                var item = link.closest('.nav-item');
                var drop = item ? item.querySelector(':scope > .menu-dropdown') : null;
                document.querySelectorAll('#navbar-nav > .nav-item > .menu-dropdown.show').forEach(function (d) {
                    if (d !== drop) d.classList.remove('show');
                });
                document.querySelectorAll('#navbar-nav > .nav-item > a.menu-link[aria-expanded="true"]').forEach(function (a) {
                    if (a !== link) a.setAttribute('aria-expanded', 'false');
                });
                if (drop) {
                    drop.classList.toggle('show');
                    link.setAttribute('aria-expanded', drop.classList.contains('show') ? 'true' : 'false');
                }
            });
        });
        document.querySelectorAll('#navbar-nav .menu-group > a.menu-group-link[data-bs-toggle="collapse"]').forEach(function (link) {
            if (link.dataset.hmenuBound) return;
            link.dataset.hmenuBound = '1';
            link.addEventListener('click', function (e) {
                e.preventDefault();
                e.stopPropagation();
                var item = link.closest('.menu-group');
                var drop = item ? item.querySelector(':scope > .menu-flyout') : null;
                var parent = link.closest('.menu-dropdown');
                if (parent) {
                    parent.querySelectorAll(':scope > ul > .menu-group > .menu-flyout.show').forEach(function (d) {
                        if (d !== drop) d.classList.remove('show');
                    });
                }
                if (drop) {
                    drop.classList.toggle('show');
                    link.setAttribute('aria-expanded', drop.classList.contains('show') ? 'true' : 'false');
                }
            });
        });
        if (!document.documentElement.dataset.hmenuDocBound) {
            document.documentElement.dataset.hmenuDocBound = '1';
            document.addEventListener('click', function (e) {
                if (e.target && e.target.closest && e.target.closest('#navbar-nav > .nav-item')) return;
                document.querySelectorAll('#navbar-nav > .nav-item > .menu-dropdown.show').forEach(function (d) {
                    d.classList.remove('show');
                });
                document.querySelectorAll('#navbar-nav > .nav-item > a.menu-link[aria-expanded="true"]').forEach(function (a) {
                    a.setAttribute('aria-expanded', 'false');
                });
            });
        }
    }
    unwrapNavbarSimpleBar();
    flattenMoreMenu();
    setupHorizontalMenus();
    setTimeout(function () { unwrapNavbarSimpleBar(); flattenMoreMenu(); setupHorizontalMenus(); }, 50);
    setTimeout(function () { unwrapNavbarSimpleBar(); flattenMoreMenu(); setupHorizontalMenus(); }, 400);
    window.addEventListener('resize', syncHMenuOffset);
    window.addEventListener('load', function () {
        unwrapNavbarSimpleBar();
        flattenMoreMenu();
        setupHorizontalMenus();
        setTimeout(function () { unwrapNavbarSimpleBar(); flattenMoreMenu(); setupHorizontalMenus(); }, 200);
    });
})();
</script>
@endunless
<script>
(function () {
    document.addEventListener('show.bs.modal', function (e) {
        var modal = e.target;
        if (!modal || !modal.classList || !modal.classList.contains('modal')) return;
        if (modal.parentElement !== document.body) {
            document.body.appendChild(modal);
        }
    });
})();
</script>
<script>
/* Edge Issues: keep form labels/ids/autocomplete valid even after Select2/modals */
(function () {
    var seq = 0;
    function uniqueId(base, el) {
        var id = base;
        var n = 2;
        while (document.getElementById(id) && document.getElementById(id) !== el) {
            id = base + '_' + n;
            n += 1;
        }
        return id;
    }
    function isLabelable(el) {
        if (!el || !el.tagName) return false;
        var tag = el.tagName.toLowerCase();
        if (tag === 'input') {
            var t = (el.getAttribute('type') || 'text').toLowerCase();
            return t !== 'hidden';
        }
        return tag === 'select' || tag === 'textarea' || tag === 'button' || tag === 'meter' || tag === 'output' || tag === 'progress';
    }
    function demoteLabel(lab) {
        if (!lab || !lab.parentNode) return;
        var text = (lab.textContent || '').replace(/\u00a0/g, ' ').trim();
        var div = document.createElement(text ? 'div' : 'span');
        div.className = lab.className || 'form-label';
        if (!text) {
            div.className = lab.className || 'form-label mb-0 d-block';
            div.innerHTML = '&nbsp;';
        } else {
            while (lab.firstChild) div.appendChild(lab.firstChild);
        }
        lab.replaceWith(div);
    }
    function cleanupStaleSelect2Labels() {
        // Dropdown close leaves <label for="select2_search_*"> pointing at removed inputs
        document.querySelectorAll('label[for^="select2_search_"], label[id$="_label"]').forEach(function (lab) {
            var fid = (lab.getAttribute('for') || '').trim();
            var target = fid ? document.getElementById(fid) : null;
            if (!target || !target.classList || !target.classList.contains('select2-search__field')) {
                if (!fid || fid.indexOf('select2_search_') === 0 || (lab.id && lab.id.indexOf('select2_search_') === 0)) {
                    lab.remove();
                }
            }
        });
    }
    function tagSelect2Search() {
        cleanupStaleSelect2Labels();
        document.querySelectorAll('.select2-search__field').forEach(function (el) {
            if (!el.getAttribute('id')) {
                seq += 1;
                var base = 'select2_search_' + seq;
                var container = el.closest('.select2-container');
                var sid = container ? container.getAttribute('data-select2-id') : '';
                if (sid) {
                    var select = document.querySelector('select[data-select2-id="' + sid + '"]');
                    if (select && select.id) base = 'select2_search_' + select.id;
                }
                el.setAttribute('id', uniqueId(base, el));
            }
            // aria-label only — extra <label for> goes stale when Select2 destroys the search box
            if (!el.getAttribute('aria-label')) el.setAttribute('aria-label', 'Search');
            if (!el.getAttribute('autocomplete')) el.setAttribute('autocomplete', 'off');
            var stale = document.getElementById(el.id + '_label');
            if (stale && stale.tagName === 'LABEL') stale.remove();
        });
    }
    function fillMissingIdName() {
        var skip = { hidden: 1, button: 1, submit: 1, reset: 1, image: 1 };
        document.querySelectorAll('input, select, textarea').forEach(function (el) {
            var type = (el.getAttribute('type') || '').toLowerCase();
            if (skip[type]) return;
            if (!el.getAttribute('id')) {
                seq += 1;
                var base = el.getAttribute('name') ? String(el.getAttribute('name')).replace(/[^a-zA-Z0-9_-]/g, '_') : ('np_field_' + seq);
                if (!base) base = 'np_field_' + seq;
                el.setAttribute('id', uniqueId(base, el));
            }
            if (!el.getAttribute('name') && el.id) el.setAttribute('name', el.id);
        });
    }
    function dedupeFormFieldIds() {
        // Edge: "Duplicate form field id in the same form" (e.g. AJAX row selects)
        document.querySelectorAll('form').forEach(function (form) {
            var seen = Object.create(null);
            form.querySelectorAll('input, select, textarea').forEach(function (el) {
                var id = el.getAttribute('id');
                if (!id) return;
                if (!seen[id]) {
                    seen[id] = el;
                    return;
                }
                seq += 1;
                el.setAttribute('id', uniqueId(id + '_' + seq, el));
            });
        });
    }
    function fixOrphanLabels() {
        cleanupStaleSelect2Labels();
        document.querySelectorAll('label[for]').forEach(function (lab) {
            var fid = (lab.getAttribute('for') || '').trim();
            var target = fid ? document.getElementById(fid) : null;
            if (fid && isLabelable(target)) return;
            // Try nearby control before dropping for=
            var near = lab.parentElement && lab.parentElement.querySelector('input:not([type="hidden"]), select, textarea');
            if (near) {
                if (!near.id) {
                    seq += 1;
                    near.id = uniqueId('np_field_' + seq, near);
                }
                lab.htmlFor = near.id;
                return;
            }
            if (!fid || !target) {
                demoteLabel(lab);
                return;
            }
            // for= points at non-labelable node (div/span) — Edge flags this
            lab.removeAttribute('for');
            demoteLabel(lab);
        });
        document.querySelectorAll('label:not([for])').forEach(function (lab) {
            if (lab.querySelector('input, select, textarea')) return;
            var near = lab.parentElement && lab.parentElement.querySelector('input:not([type="hidden"]), select, textarea');
            if (near) {
                if (!near.id) {
                    seq += 1;
                    near.id = uniqueId('np_field_' + seq, near);
                }
                lab.htmlFor = near.id;
                return;
            }
            var prev = lab.previousElementSibling;
            if (prev && /^(INPUT|SELECT|TEXTAREA)$/.test(prev.tagName) && prev.type !== 'hidden') {
                if (!prev.id) {
                    seq += 1;
                    prev.id = uniqueId('np_field_' + seq, prev);
                }
                lab.htmlFor = prev.id;
                return;
            }
            demoteLabel(lab);
        });
    }
    function ensureAutocomplete() {
        document.querySelectorAll('input, select, textarea').forEach(function (el) {
            if (el.getAttribute('autocomplete')) return;
            var type = (el.getAttribute('type') || '').toLowerCase();
            var key = ((el.getAttribute('name') || '') + ' ' + (el.id || '') + ' ' + type).toLowerCase();
            var val = 'off';
            if (type === 'email' || key.indexOf('email') !== -1) val = 'email';
            else if (type === 'password' && key.indexOf('current') !== -1) val = 'current-password';
            else if (type === 'password' || key.indexOf('password') !== -1 || /(^|_)pin($|_)/.test(key.replace(/\s+/g, '_'))) val = 'new-password';
            else if (type === 'tel' || key.indexOf('mobile') !== -1 || key.indexOf('phone') !== -1 || key.indexOf('tel') !== -1) val = 'tel';
            else if (key.indexOf('first_name') !== -1 || key.indexOf('firstname') !== -1) val = 'given-name';
            else if (key.indexOf('last_name') !== -1 || key.indexOf('lastname') !== -1) val = 'family-name';
            else if (key.indexOf('username') !== -1) val = 'username';
            else if (key.indexOf('otp') !== -1) val = 'one-time-code';
            else if (key.indexOf('city') !== -1) val = 'address-level2';
            else if (key.indexOf('state') !== -1) val = 'address-level1';
            else if (/\bname\b/.test(key) || key.indexOf('outlet') !== -1) val = 'organization';
            el.setAttribute('autocomplete', val);
        });
    }
    function runA11yPass() {
        fillMissingIdName();
        dedupeFormFieldIds();
        ensureAutocomplete();
        fixOrphanLabels();
        tagSelect2Search();
    }
    function onReady() {
        runA11yPass();
        setTimeout(runA11yPass, 300);
        setTimeout(runA11yPass, 1200);
        if (window.jQuery) {
            jQuery(document).on('select2:open select2:opening select2:close select2:closing shown.bs.modal hidden.bs.modal', function () {
                setTimeout(runA11yPass, 0);
            });
        }
        document.addEventListener('shown.bs.modal', function () {
            setTimeout(runA11yPass, 0);
        });
        if (window.MutationObserver && document.body) {
            var scheduled = null;
            var mo = new MutationObserver(function () {
                if (scheduled) return;
                scheduled = setTimeout(function () {
                    scheduled = null;
                    runA11yPass();
                }, 100);
            });
            mo.observe(document.body, { childList: true, subtree: true });
        }
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', onReady);
    } else {
        onReady();
    }
})();
</script>
