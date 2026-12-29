<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Edit Student | Student Management System</title>

    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body>
    <x-authenticated-navigation />
    <main class="students-page" id="main-content" tabindex="-1">

        <!-- Page header -->
        <header class="students-page__header">
            <div>
                <h1>Edit Student</h1>
                <p>Update the registered student information.</p>
            </div>

            <a href="{{ route('students.show', $student) }}"
               class="students-page__button students-page__button--secondary">
                Cancel
            </a>
        </header>

        <!-- Editing form -->
        <section class="student-edit-form">

            <form action="{{ route('students.update', $student) }}"
                  method="POST">

                @csrf
                @method('PUT')

                <!-- Validation errors -->
                @if ($errors->any())
                    <div class="student-edit-form__errors" role="alert">
                        <strong>Please correct the following errors:</strong>

                        <ul>
                            @foreach ($errors->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                <!-- Personal information -->
                <div class="student-edit-form__section">

                    <h2>Personal Information</h2>

                    <div class="student-edit-form__grid">

                        <div class="student-edit-form__field">
                            <label for="first_name">First Name</label>

                            <input
                                type="text"
                                id="first_name"
                                name="first_name" @error('first_name') aria-invalid="true" aria-describedby="first_name-error" @enderror
                                value="{{ \App\Support\FormInput::scalar('first_name', $student->first_name) }}"
                                maxlength="100"
                                required
                            >

                            @error('first_name')
                                <span class="student-edit-form__error" id="first_name-error">
                                    {{ $message }}
                                </span>
                            @enderror
                        </div>

                        <div class="student-edit-form__field">
                            <label for="last_name">Last Name</label>

                            <input
                                type="text"
                                id="last_name"
                                name="last_name" @error('last_name') aria-invalid="true" aria-describedby="last_name-error" @enderror
                                value="{{ \App\Support\FormInput::scalar('last_name', $student->last_name) }}"
                                maxlength="100"
                                required
                            >

                            @error('last_name')
                                <span class="student-edit-form__error" id="last_name-error">
                                    {{ $message }}
                                </span>
                            @enderror
                        </div>

                        <div class="student-edit-form__field">
                            <label for="date_of_birth">Date of Birth</label>

                            <input
                                type="date"
                                id="date_of_birth"
                                name="date_of_birth" @error('date_of_birth') aria-invalid="true" aria-describedby="date_of_birth-error" @enderror
                                value="{{ \App\Support\FormInput::scalar('date_of_birth', $student->date_of_birth ? \Illuminate\Support\Carbon::parse($student->date_of_birth)->format('Y-m-d') : '') }}"
                            >

                            @error('date_of_birth')
                                <span class="student-edit-form__error" id="date_of_birth-error">
                                    {{ $message }}
                                </span>
                            @enderror
                        </div>

                    </div>

                </div>

                <!-- Contact information -->
                <div class="student-edit-form__section">

                    <h2>Contact Information</h2>

                    <div class="student-edit-form__grid">

                        <div class="student-edit-form__field">
                            <label for="email">Email Address</label>

                            <input
                                type="email"
                                id="email"
                                name="email" @error('email') aria-invalid="true" aria-describedby="email-error" @enderror
                                value="{{ \App\Support\FormInput::scalar('email', $student->email) }}"
                                maxlength="255"
                            >

                            @error('email')
                                <span class="student-edit-form__error" id="email-error">
                                    {{ $message }}
                                </span>
                            @enderror
                        </div>

                        <div class="student-edit-form__field">
                            <label for="phone">Phone Number</label>

                            <input
                                type="text"
                                id="phone"
                                name="phone" @error('phone') aria-invalid="true" aria-describedby="phone-error" @enderror
                                value="{{ \App\Support\FormInput::scalar('phone', $student->phone) }}"
                                maxlength="30"
                            >

                            @error('phone')
                                <span class="student-edit-form__error" id="phone-error">
                                    {{ $message }}
                                </span>
                            @enderror
                        </div>

                    </div>

                </div>

                <!-- Academic information -->
                <div class="student-edit-form__section">

                    <h2>Academic Information</h2>

                    <div class="student-edit-form__grid">

                        <div class="student-edit-form__field">
                            <label for="student_number">
                                Student Number
                            </label>

                            <input
                                type="text"
                                id="student_number"
                                name="student_number" @error('student_number') aria-invalid="true" aria-describedby="student_number-error" @enderror
                                value="{{ \App\Support\FormInput::scalar('student_number', $student->student_number) }}"
                                maxlength="20"
                                required
                            >

                            @error('student_number')
                                <span class="student-edit-form__error" id="student_number-error">
                                    {{ $message }}
                                </span>
                            @enderror
                        </div>

                        <div class="student-edit-form__field">
                            <label for="enrollment_date">
                                Enrollment Date
                            </label>

                            <input
                                type="date"
                                id="enrollment_date"
                                name="enrollment_date" @error('enrollment_date') aria-invalid="true" aria-describedby="enrollment_date-error" @enderror
                                value="{{ \App\Support\FormInput::scalar('enrollment_date', \Illuminate\Support\Carbon::parse($student->enrollment_date)->format('Y-m-d')) }}"
                                required
                            >

                            @error('enrollment_date')
                                <span class="student-edit-form__error" id="enrollment_date-error">
                                    {{ $message }}
                                </span>
                            @enderror
                        </div>

                        <div class="student-edit-form__field">
                            <label for="status">Student Status</label>

                            <select id="status" name="status" @error('status') aria-invalid="true" aria-describedby="status-error" @enderror required>
                                <option value="active"
                                    @selected(\App\Support\FormInput::scalar('status', $student->status) === 'active')>
                                    Active
                                </option>

                                <option value="inactive"
                                    @selected(\App\Support\FormInput::scalar('status', $student->status) === 'inactive')>
                                    Inactive
                                </option>
                            </select>

                            @error('status')
                                <span class="student-edit-form__error" id="status-error">
                                    {{ $message }}
                                </span>
                            @enderror
                        </div>

                    </div>

                </div>

                <!-- Form actions -->
                <div class="student-edit-form__actions">

                    <button type="submit"
                            class="students-page__button">
                        Update Student
                    </button>

                    <a href="{{ route('students.show', $student) }}"
                       class="students-page__button students-page__button--secondary">
                        Cancel
                    </a>

                </div>

            </form>

        </section>

    </main>

</body>
</html>