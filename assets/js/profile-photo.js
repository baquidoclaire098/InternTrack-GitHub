document.addEventListener('DOMContentLoaded', function () {

    const photoInput = document.getElementById('profilePhoto');
    const photoPreview = document.getElementById('profilePhotoPreview');
    const removePhoto = document.getElementById('removePhoto');

    if (!photoInput || !photoPreview) return;

    const originalContent = photoPreview.innerHTML;
    const initials = photoPreview.dataset.initials;

    let previewUrl = null;

    function clearPreviewUrl() {
        if (previewUrl) {
            URL.revokeObjectURL(previewUrl);
            previewUrl = null;
        }
    }

    photoInput.addEventListener('change', function () {

        clearPreviewUrl();

        const file = this.files[0];

        if (!file) {
            photoPreview.innerHTML = originalContent;
            return;
        }

        const allowedTypes = [
            'image/jpeg',
            'image/png',
            'image/webp'
        ];

        if (!allowedTypes.includes(file.type)) {
            alert('Only JPG, JPEG, PNG, and WEBP images are allowed.');
            this.value = '';
            photoPreview.innerHTML = originalContent;
            return;
        }

        if (file.size > 2 * 1024 * 1024) {
            alert('Profile photo must not exceed 2 MB.');
            this.value = '';
            photoPreview.innerHTML = originalContent;
            return;
        }

        if (removePhoto) {
            removePhoto.checked = false;
        }

        previewUrl = URL.createObjectURL(file);

        const image = document.createElement('img');

        image.src = previewUrl;
        image.alt = 'Profile photo preview';
        image.className = 'profile-avatar-image';

        photoPreview.replaceChildren(image);

    });

    if (removePhoto) {

        removePhoto.addEventListener('change', function () {

            clearPreviewUrl();

            if (this.checked) {

                photoInput.value = '';
                photoPreview.textContent = initials;

            } else {

                photoPreview.innerHTML = originalContent;

            }

        });

    }

});