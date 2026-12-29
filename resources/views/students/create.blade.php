<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Student Registration</title>

    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body>
    <x-authenticated-navigation />
    <main class="page-container" id="main-content" tabindex="-1">

        <header class="page-header">
            <h1>Student Registration</h1>
            <p>Enter the student's information below.</p>
        </header>

        @if (session('success'))
            <div class="success-message" role="status">
                {{ session('success') }}
            </div>
        @endif

        @if ($errors->any())
            <div class="error-summary" role="alert">
                <strong>Please correct the following errors:</strong>

                <ul>
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <form action="{{ route('students.store') }}" method="POST">

            @csrf

            <div class="form-grid">

                <div class="form-group">
                    <label for="student_number">Student Number *</label>

                    <input
                        type="text"
                        id="student_number"
                        name="student_number" @error('student_number') aria-invalid="true" aria-describedby="student_number-error" @enderror
                        value="{{ \App\Support\FormInput::scalar('student_number') }}"
                        maxlength="20"
                        required
                    >

                    @error('student_number')
                        <span class="field-error" id="student_number-error">{{ $message }}</span>
                    @enderror
                </div>

                <div class="form-group">
                    <label for="first_name">First Name *</label>

                    <input
                        type="text"
                        id="first_name"
                        name="first_name" @error('first_name') aria-invalid="true" aria-describedby="first_name-error" @enderror
                        value="{{ \App\Support\FormInput::scalar('first_name') }}"
                        maxlength="100"
                        autocomplete="given-name"
                        required
                    >

                    @error('first_name')
                        <span class="field-error" id="first_name-error">{{ $message }}</span>
                    @enderror
                </div>

                <div class="form-group">
                    <label for="last_name">Last Name *</label>

                    <input
                        type="text"
                        id="last_name"
                        name="last_name" @error('last_name') aria-invalid="true" aria-describedby="last_name-error" @enderror
                        value="{{ \App\Support\FormInput::scalar('last_name') }}"
                        maxlength="100"
                        autocomplete="family-name"
                        required
                    >

                    @error('last_name')
                        <span class="field-error" id="last_name-error">{{ $message }}</span>
                    @enderror
                </div>

                <div class="form-group">
                    <label for="email">Email Address</label>

                    <input
                        type="email"
                        id="email"
                        name="email" @error('email') aria-invalid="true" aria-describedby="email-error" @enderror
                        value="{{ \App\Support\FormInput::scalar('email') }}"
                        maxlength="255"
                        autocomplete="email"
                    >

                    @error('email')
                        <span class="field-error" id="email-error">{{ $message }}</span>
                    @enderror
                </div>

                <div class="form-group">
                    <label for="phone">Phone Number</label>

                    <input
                        type="tel"
                        id="phone"
                        name="phone" @error('phone') aria-invalid="true" aria-describedby="phone-error" @enderror
                        value="{{ \App\Support\FormInput::scalar('phone') }}"
                        maxlength="30"
                        autocomplete="tel"
                    >

                    @error('phone')
                        <span class="field-error" id="phone-error">{{ $message }}</span>
                    @enderror
                </div>

                <div class="form-group">
                    <label for="date_of_birth">Date of Birth</label>

                    <input
                        type="date"
                        id="date_of_birth"
                        name="date_of_birth" @error('date_of_birth') aria-invalid="true" aria-describedby="date_of_birth-error" @enderror
                        value="{{ \App\Support\FormInput::scalar('date_of_birth') }}"
                    >

                    @error('date_of_birth')
                        <span class="field-error" id="date_of_birth-error">{{ $message }}</span>
                    @enderror
                </div>

                <div class="form-group">
                    <label for="enrollment_date">Enrollment Date *</label>

                    <input
                        type="date"
                        id="enrollment_date"
                        name="enrollment_date" @error('enrollment_date') aria-invalid="true" aria-describedby="enrollment_date-error" @enderror
                        value="{{ \App\Support\FormInput::scalar('enrollment_date') }}"
                        required
                    >

                    @error('enrollment_date')
                        <span class="field-error" id="enrollment_date-error">{{ $message }}</span>
                    @enderror
                </div>

            </div>

            <div class="form-actions">
                <button type="submit">Register Student</button>
            </div>

        </form>

    </main>

</body>
</html>
