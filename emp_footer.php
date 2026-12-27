</main>
    </div>

    <script>
        (function() {
            const body = document.body;
            const toggleBtn = document.getElementById('themeToggle');
            const icon = document.getElementById('themeIcon');

            function applyTheme(mode) {
                if (mode === 'light') {
                    body.classList.add('light-mode');
                    if (icon) icon.className = 'bx bx-moon';
                } else {
                    body.classList.remove('light-mode');
                    if (icon) icon.className = 'bx bx-sun';
                }
            }

            // Apply saved preference immediately
            applyTheme(localStorage.getItem('hr2u_theme') || 'dark');

            if (toggleBtn) {
                toggleBtn.addEventListener('click', () => {
                    const next = body.classList.contains('light-mode') ? 'dark' : 'light';
                    localStorage.setItem('hr2u_theme', next);
                    applyTheme(next);
                });
            }
        })();

        function openModal(modalId) {
    const modal = document.getElementById(modalId);
    if (!modal) return;
    modal.classList.add('active');
    document.body.style.overflow = 'hidden';
}

function closeModal(modalId) {
    const modal = document.getElementById(modalId);
    if (!modal) return;
    modal.classList.remove('active');
    if (!document.querySelector('.modal-backdrop.active')) {
        document.body.style.overflow = '';
    }
}

// Close when clicking backdrop or [data-close-modal]
document.addEventListener('click', (e) => {
    if (e.target.classList.contains('modal-backdrop')) {
        closeModal(e.target.id);
    }
    const closeTrigger = e.target.closest('[data-close-modal]');
    if (closeTrigger) {
        closeModal(closeTrigger.getAttribute('data-close-modal'));
    }
});

// Close active modal on Escape key
document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') {
        document.querySelectorAll('.modal-backdrop.active').forEach(m => closeModal(m.id));
    }
});

// Reusable Delete Confirmation Helper
function confirmAction({ title, message, actionUrl, itemId, btnText = 'Confirm Delete' }) {
    document.getElementById('confirmModalTitle').textContent = title;
    document.getElementById('confirmModalMessage').textContent = message;
    document.getElementById('confirmModalForm').action = actionUrl;
    document.getElementById('confirmModalId').value = itemId;
    document.getElementById('confirmModalSubmit').textContent = btnText;
    openModal('globalConfirmModal');
}

// Notifications
document.addEventListener('DOMContentLoaded', () => {
    const toggleBtn = document.getElementById('notifToggleBtn');
    const dropdown  = document.getElementById('notifDropdown');
    const badge     = document.getElementById('notifBadge');
    const markBtn   = document.getElementById('markAllReadBtn');
    const items     = document.querySelectorAll('.notif-item[data-notif-uid]');
    const storageKey = 'hr2u_read_notifs_<?= (int)($_SESSION['user_id'] ?? 0) ?>';

    function getReadList() {
        try { return JSON.parse(localStorage.getItem(storageKey)) || []; }
        catch { return []; }
    }

    function refreshUnreadState() {
        const readList = getReadList();
        let unreadCount = 0;

        items.forEach(item => {
            const uid = item.getAttribute('data-notif-uid');
            if (!readList.includes(uid)) {
                item.classList.add('unread');
                unreadCount++;
            } else {
                item.classList.remove('unread');
            }
        });

        if (badge) {
            if (unreadCount > 0) {
                badge.textContent = unreadCount > 9 ? '9+' : unreadCount;
                badge.style.display = 'inline-flex';
            } else {
                badge.style.display = 'none';
            }
        }
    }

    if (toggleBtn && dropdown) {
        toggleBtn.addEventListener('click', (e) => {
            e.stopPropagation();
            dropdown.classList.toggle('open');
        });

        document.addEventListener('click', (e) => {
            if (!e.target.closest('#notifWrapper')) {
                dropdown.classList.remove('open');
            }
        });
    }

    items.forEach(item => {
        item.addEventListener('click', () => {
            const uid = item.getAttribute('data-notif-uid');
            const readList = getReadList();
            if (!readList.includes(uid)) {
                readList.push(uid);
                localStorage.setItem(storageKey, JSON.stringify(readList));
            }
        });
    });

    if (markBtn) {
        markBtn.addEventListener('click', () => {
            const allUids = Array.from(items).map(el => el.getAttribute('data-notif-uid'));
            localStorage.setItem(storageKey, JSON.stringify(allUids));
            refreshUnreadState();
        });
    }

    refreshUnreadState();
});

(function() {
    const sidebar  = document.querySelector('.sidebar');
    const overlay  = document.getElementById('sidebarOverlay');
    const openBtn  = document.getElementById('mobileMenuBtn');
    const closeBtn = document.getElementById('mobileCloseBtn');

    function closeMobileSidebar() {
        sidebar?.classList.remove('open');
        overlay?.classList.remove('active');
    }

    openBtn?.addEventListener('click', function() {
        sidebar?.classList.add('open');
        overlay?.classList.add('active');
    });

    closeBtn?.addEventListener('click', closeMobileSidebar);
    overlay?.addEventListener('click', closeMobileSidebar);
})();
    </script>
</body>
</html>