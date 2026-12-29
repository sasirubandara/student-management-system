<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Edit Teaching Assignment | Student Management System</title>

    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>

<body>

    <x-authenticated-navigation />

    <main class="page-container" id="main-content" tabindex="-1">

        <header class="page-header">
            <h1>Edit Teaching Assignment</h1>
            <p>Update the teacher, academic class or subject for this assignment.</p>
        </header>

        <a href="{{ route('teaching-assignments.show', $teachingAssignment) }}"
           class="students-page__button students-page__button--secondary">
            Back to Assignment
        </a>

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

        <form
            action="{{ route('teaching-assignments.update', $teachingAssignment) }}"
            method="POST"
        >

            @csrf
            @method('PUT')

            <div class="form-grid">

                {{-- Teacher --}}
                <div class="form-group">

                    <label for="teacher_id">Teacher *</label>

                    <select id="teacher_id" name="teacher_id" required>

                        <option value="">Select a teacher</option>

                        @foreach ($teachers as $teacher)
                            <option
                                value="{{ $teacher->id }}"
                                @selected(
                                    \App\Support\FormInput::scalar('teacher_id', $teachingAssignment->teacher_id) == $teacher->id
                                )
                            >
                                {{ $teacher->teacher_number }} -
                                {{ $teacher->first_name }}
                                {{ $teacher->last_name }}
                            </option>
                        @endforeach

                    </select>

                    @error('teacher_id')
                        <span class="field-error">{{ $message }}</span>
                    @enderror

                </div>

                {{-- Academic Class --}}
                <div class="form-group">

                    <label for="academic_class_id">Academic Class *</label>

                    <select
                        id="academic_class_id" data-teaching-class
                        name="academic_class_id"
                        required
                    >

                        <option value="">Select an academic class</option>

                        @foreach ($academicClasses as $academicClass)
                            <option
                                value="{{ $academicClass->id }}"
                                @selected(
                                    \App\Support\FormInput::scalar('academic_class_id', $teachingAssignment->academic_class_id)
                                    == $academicClass->id
                                )
                            >
                                {{ $academicClass->name }}
                                ({{ $academicClass->code }})
                            </option>
                        @endforeach

                    </select>

                    @error('academic_class_id')
                        <span class="field-error">{{ $message }}</span>
                    @enderror

                </div>

                {{-- Subject --}}
                <div class="form-group">

                    <label for="subject_id">Subject *</label>

                    <select
                        id="subject_id"
                        name="subject_id"
                        required
                        disabled
                    >

                        <option value="">Select an academic class first</option>

                        @foreach ($academicClasses as $academicClass)
                            @foreach ($academicClass->subjects as $subject)
                                <option
                                    value="{{ $subject->id }}"
                                    data-class-id="{{ $academicClass->id }}"
                                    @selected(
                                        \App\Support\FormInput::scalar('academic_class_id', $teachingAssignment->academic_class_id)
                                            == $academicClass->id
                                        &&
                                        \App\Support\FormInput::scalar('subject_id', $teachingAssignment->subject_id)
                                            == $subject->id
                                    )
                                >
                                    {{ $subject->name }}
                                    ({{ $subject->code }})
                                </option>
                            @endforeach
                        @endforeach

                    </select>

                    @error('subject_id')
                        <span class="field-error">{{ $message }}</span>
                    @enderror

                </div>

            </div>

            <div class="form-actions">

                <button type="submit">
                    Update Assignment
                </button>

                <a href="{{ route('teaching-assignments.show', $teachingAssignment) }}"
                   class="students-page__button students-page__button--secondary">
                    Cancel
                </a>

            </div>

        </form>

    </main>

</body>
</html>