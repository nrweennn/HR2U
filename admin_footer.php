</main>
    </div>

    <div class="modal-backdrop" id="globalConfirmModal">
    <div class="modal-box modal-sm">
        <div class="modal-header">
            <h3 class="modal-title"><i class='bx bx-error-circle'></i> <span id="confirmModalTitle">Confirm Action</span></h3>
            <button type="button" class="modal-close" data-close-modal="globalConfirmModal"><i class='bx bx-x'></i></button>
        </div>
        <form id="confirmModalForm" method="POST">
            <div class="modal-body" style="text-align:center;">
                <div class="confirm-icon-wrap"><i class='bx bx-trash'></i></div>
                <p id="confirmModalMessage" style="margin:0; line-height:1.55;">Are you sure you want to proceed with this action?</p>
                <input type="hidden" name="id" id="confirmModalId">
                <input type="hidden" name="action" value="delete">
            </div>
            <div class="modal-footer" style="justify-content:center;">
                <button type="button" class="btn btn-secondary" data-close-modal="globalConfirmModal">Cancel</button>
                <button type="submit" id="confirmModalSubmit" class="btn btn-danger">Confirm Delete</button>
            </div>
        </form>
    </div>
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

            applyTheme(localStorage.getItem('hr2u_theme') || 'dark');

            if (toggleBtn) {
                toggleBtn.addEventListener('click', () => {
                    const next = body.classList.contains('light-mode') ? 'dark' : 'light';
                    localStorage.setItem('hr2u_theme', next);
                    applyTheme(next);
                });
            }
        })();
        (function() {
            const sidebar  = document.getElementById('adminSidebar');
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