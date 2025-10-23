document.addEventListener('DOMContentLoaded', function() {
    const errorModal = new bootstrap.Modal(document.getElementById('errorModal'));
    const section = new URLSearchParams(window.location.search).get('section');
    const sectionCard = document.querySelector(`[data-section="${section}"]`);
    if (sectionCard) {
        const sectionTitle = sectionCard.querySelector('.card-title').textContent;
        document.getElementById('errorSectionName').textContent = sectionTitle;
    }
    errorModal.show();
});

document.querySelectorAll('.section-card').forEach(card => {
    card.addEventListener('click', () => {
        const section = card.dataset.section;
        const sectionTitle = card.querySelector('.card-title').textContent;
        document.getElementById('sectionInput').value = section;
        document.getElementById('sectionName').textContent = sectionTitle;
        new bootstrap.Modal(document.getElementById('loginModal')).show();
    });
});

document.getElementById('togglePassword').addEventListener('click', function() {
    const passwordInput = document.querySelector('input[name="password"]');
    const icon = this.querySelector('i');
    
    if (passwordInput.type === 'password') {
        passwordInput.type = 'text';
        icon.classList.remove('fa-eye');
        icon.classList.add('fa-eye-slash');
    } else {
        passwordInput.type = 'password';
        icon.classList.remove('fa-eye-slash');
        icon.classList.add('fa-eye');
    }
});