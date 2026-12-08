
document.addEventListener('DOMContentLoaded', function () {

    // ROLE SELECTION
    const roleSelect = document.getElementById('role');

    const studentFields = document.getElementById('student-fields');
    const supervisorFields = document.getElementById('supervisor-fields');
    const coordinatorFields = document.getElementById('coordinator-fields');

    function updateRoleFields() {
        const role = roleSelect.value;

        // Show only fields for the selected role
        studentFields.hidden = role !== 'student';
        supervisorFields.hidden = role !== 'supervisor';
        coordinatorFields.hidden = role !== 'coordinator';

        // Student required fields
        document.getElementById('school_id').required =
            role === 'student';

        document.getElementById('program').required =
            role === 'student';

        document.getElementById('year_level').required =
            role === 'student';

        // Supervisor required field
        document.getElementById('company_id').required =
            role === 'supervisor';

        // Coordinator required field
        document.getElementById('invitation_code').required =
            role === 'coordinator';

        // Disable fields belonging to other roles
        document.querySelectorAll('.role-fields').forEach(function (section) {
            const isActive = !section.hidden;

            section.querySelectorAll('input, select, textarea').forEach(
                function (field) {
                    field.disabled = !isActive;
                }
            );
        });
    }

    roleSelect.addEventListener('change', updateRoleFields);

    // Apply correct fields when page loads
    updateRoleFields();


    // SHOW / HIDE PASSWORD
    const toggleButtons = document.querySelectorAll('.toggle-password');

    toggleButtons.forEach(function (button) {

        button.addEventListener('click', function () {

            const targetId = button.getAttribute('data-target');
            const passwordInput = document.getElementById(targetId);

            if (!passwordInput) return;

            const isHidden = passwordInput.type === 'password';

            passwordInput.type = isHidden ? 'text' : 'password';

            button.textContent = isHidden ? 'Hide' : 'Show';

            button.setAttribute(
                'aria-label',
                (isHidden ? 'Hide ' : 'Show ') +
                (targetId === 'confirm_password'
                    ? 'confirm password'
                    : 'password')
            );

        });

    });

        // EMAIL OTP VERIFICATION

    const emailInput = document.getElementById('email');
    const sendOtpBtn = document.getElementById('sendOtpBtn');
    const verifyOtpBtn = document.getElementById('verifyOtpBtn');
    const otpSection = document.getElementById('otpSection');
    const otpInput = document.getElementById('emailOtp');
    const otpMessage = document.getElementById('otpMessage');

    const registerForm = document.querySelector(
        'form[action="register.php"]'
    );

    const csrfToken = registerForm.querySelector(
        'input[name="csrf_token"]'
    ).value;

    let verifiedEmail = '';
    let requestedEmail = '';
    let cooldownTimer = null;
    let busy = false;

    function getEmail() {
        return emailInput.value.trim().toLowerCase();
    }

    function showOtpMessage(message, type) {
        otpMessage.textContent = message;
        otpMessage.className = 'otp-message ' + type;
    }

    function startCooldown() {

        clearInterval(cooldownTimer);

        let seconds = 60;

        sendOtpBtn.disabled = true;
        sendOtpBtn.textContent = `Resend (${seconds}s)`;

        cooldownTimer = setInterval(function () {

            seconds--;

            if (seconds <= 0) {

                clearInterval(cooldownTimer);
                cooldownTimer = null;

                sendOtpBtn.disabled =
                    busy || verifiedEmail === getEmail();

                sendOtpBtn.textContent =
                    verifiedEmail === getEmail()
                        ? 'Verified'
                        : 'Resend OTP';

            } else {

                sendOtpBtn.textContent =
                    `Resend (${seconds}s)`;
            }

        }, 1000);
    }

    async function otpRequest(action, email, otp = '') {

        const data = new URLSearchParams();

        data.append('action', action);
        data.append('email', email);
        data.append('otp', otp);
        data.append('csrf_token', csrfToken);

        const response = await fetch('email_otp.php', {
            method: 'POST',
            headers: {
                'Content-Type':
                    'application/x-www-form-urlencoded'
            },
            body: data.toString()
        });

        return await response.json();
    }

    // SEND OTP

    sendOtpBtn.addEventListener('click', async function () {

        if (busy) return;

        const email = getEmail();

        if (!email || !emailInput.checkValidity()) {

            showOtpMessage(
                'Please enter a valid email address.',
                'error'
            );

            emailInput.focus();
            return;
        }

        busy = true;
        emailInput.readOnly = true;
        sendOtpBtn.disabled = true;
        verifyOtpBtn.disabled = true;
        sendOtpBtn.textContent = 'Sending...';

        showOtpMessage(
            'Sending verification code...',
            'info'
        );

        try {

            const result = await otpRequest('send', email);

            if (result.success) {

                requestedEmail = email;
                verifiedEmail = '';

                otpSection.hidden = false;
                otpInput.value = '';

                emailInput.classList.remove('verified');

                showOtpMessage(result.message, 'success');

                startCooldown();

                otpInput.focus();

            } else {

                showOtpMessage(result.message, 'error');
            }

        } catch (error) {

            showOtpMessage(
                'Unable to send OTP. Please try again.',
                'error'
            );

        } finally {

            busy = false;
            emailInput.readOnly = false;
            verifyOtpBtn.disabled = false;

            if (!cooldownTimer) {

                sendOtpBtn.disabled = false;
                sendOtpBtn.textContent = 'Send OTP';
            }
        }

    });

    // VERIFY OTP

    verifyOtpBtn.addEventListener('click', async function () {

        if (busy) return;

        const email = getEmail();
        const otp = otpInput.value.trim();

        if (email !== requestedEmail) {

            showOtpMessage(
                'Please request a code for this email.',
                'error'
            );

            return;
        }

        if (!/^[0-9]{6}$/.test(otp)) {

            showOtpMessage(
                'Please enter a valid 6-digit code.',
                'error'
            );

            return;
        }

        busy = true;
        emailInput.readOnly = true;
        sendOtpBtn.disabled = true;
        verifyOtpBtn.disabled = true;
        verifyOtpBtn.textContent = 'Verifying...';

        try {

            const result = await otpRequest(
                'verify',
                email,
                otp
            );

            if (result.success) {

                verifiedEmail = email;

                clearInterval(cooldownTimer);
                cooldownTimer = null;

                otpSection.hidden = true;

                emailInput.classList.add('verified');

                sendOtpBtn.textContent = 'Verified';
                sendOtpBtn.disabled = true;

                showOtpMessage(
                    'Email successfully verified.',
                    'success'
                );

            } else {

                showOtpMessage(result.message, 'error');
            }

        } catch (error) {

            showOtpMessage(
                'Unable to verify OTP. Please try again.',
                'error'
            );

        } finally {

            busy = false;
            emailInput.readOnly = false;
            verifyOtpBtn.disabled = false;
            verifyOtpBtn.textContent = 'Verify';

            sendOtpBtn.disabled =
                cooldownTimer !== null ||
                verifiedEmail === getEmail();
        }

    });

    // RESET VERIFICATION WHEN EMAIL CHANGES

    emailInput.addEventListener('input', function () {

        verifiedEmail = '';
        requestedEmail = '';

        clearInterval(cooldownTimer);
        cooldownTimer = null;

        emailInput.classList.remove('verified');

        otpSection.hidden = true;
        otpInput.value = '';

        sendOtpBtn.disabled = false;
        sendOtpBtn.textContent = 'Send OTP';

        showOtpMessage('', '');
    });

    // ALLOW NUMBERS ONLY IN OTP INPUT

    otpInput.addEventListener('input', function () {

        otpInput.value = otpInput.value
            .replace(/[^0-9]/g, '')
            .slice(0, 6);
    });

    // PREVENT REGISTRATION WITHOUT VERIFIED EMAIL

    registerForm.addEventListener('submit', function (event) {

        if (
            busy ||
            !verifiedEmail ||
            verifiedEmail !== getEmail()
        ) {

            event.preventDefault();

            showOtpMessage(
                'Please verify your email address first.',
                'error'
            );

            emailInput.focus();
        }

    });

});
