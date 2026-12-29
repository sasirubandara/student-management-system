<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Create Examination | Student Management System</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body>

    <x-authenticated-navigation />

    <main class="page-container students-page" id="main-content" tabindex="-1">

        <header class="page-header">
            <div>
                <h1>Create Examination</h1>
                <p>Create an examination for an assigned class and subject.</p>
            </div>

            <a href="{{ route('examinations.index') }}"
               class="students-page__button">
                Back to Examinations
            </a>
        </header>

        @if ($errors->any())
            <div class="alert alert-error">
                <ul>
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        @if ($teachingAssignments->isEmpty())

            <p>
                No active teaching assignments are currently available.
                Create an active teaching assignment before scheduling an examination.
            </p>

        @else

            <form
                method="POST"
                action="{{ route('examinations.store') }}"
                class="form-container"
            >

                @csrf

                <div class="form-group">
                    <label for="teaching_assignment_id">
                        Teaching Assignment
                    </label>

                    <select
                        id="teaching_assignment_id"
                        name="teaching_assignment_id"
                        required
                    >
                        <option value="">Select a teaching assignment</option>

                        @foreach ($teachingAssignments as $assignment)
                            <option
                                value="{{ $assignment->id }}"
                                @selected(\App\Support\FormInput::scalar('teaching_assignment_id') == $assignment->id)
                            >
                                {{ $assignment->teacher->teacher_number }}
                                -
                                {{ $assignment->teacher->first_name }}
                                {{ $assignment->teacher->last_name }}
                                |
                                {{ $assignment->academicClass->name }}
                                |
                                {{ $assignment->subject->name }}
                            </option>
                        @endforeach

                    </select>
                </div>

                <div class="form-group">
                    <label for="title">Examination Title</label>

                    <input
                        type="text"
                        id="title"
                        name="title"
                        value="{{ \App\Support\FormInput::scalar('title') }}"
                        maxlength="150"
                        required
                    >
                </div>

                <div class="form-group">
                    <label for="exam_type">Examination Type</label>

                    <select id="exam_type" name="exam_type" required>
                        <option value="">Select examination type</option>

                        @foreach (\App\Models\Examination::EXAM_TYPES as $type)
                            <option
                                value="{{ $type }}"
                                @selected(\App\Support\FormInput::scalar('exam_type') === $type)
                            >
                                {{ ucwords(str_replace('_', ' ', $type)) }}
                            </option>
                        @endforeach
                    </select>
                </div>

                <div class="form-group">
                    <label for="exam_date">Examination Date</label>

                    <input
                        type="date"
                        id="exam_date"
                        name="exam_date"
                        value="{{ \App\Support\FormInput::scalar('exam_date') }}"
                        required
                    >
                </div>

                <div class="form-group">
                    <label for="academic_term_id">
                        Academic Term (Optional)
                    </label>

                    <select
                        id="academic_term_id"
                        name="academic_term_id"
                    >
                        <option value="">Not scheduled to a term</option>

                        @foreach ($academicTerms as $term)
                            <option
                                value="{{ $term->id }}"
                                @selected(\App\Support\FormInput::scalar('academic_term_id') == $term->id)
                            >
                                {{ $term->academicYear->name }}
                                —
                                {{ $term->name }}
                                ({{ $term->start_date->format('d M Y') }}
                                to
                                {{ $term->end_date->format('d M Y') }})
                            </option>
                        @endforeach
                    </select>

                    <p>
                        Select a term that matches the teaching assignment's
                        academic year and contains the examination date.
                    </p>
                </div>

                <div class="form-group">
                    <label for="start_time">
                        Start Time (Optional)
                    </label>

                    <input
                        type="time"
                        id="start_time"
                        name="start_time"
                        value="{{ \App\Support\FormInput::scalar('start_time') }}"
                        step="60"
                    >
                </div>

                <div class="form-group">
                    <label for="end_time">
                        End Time (Optional)
                    </label>

                    <input
                        type="time"
                        id="end_time"
                        name="end_time"
                        value="{{ \App\Support\FormInput::scalar('end_time') }}"
                        step="60"
                    >
                </div>

                <p>
                    To schedule an examination, provide the academic term,
                    start time, and end time together. Leave all three
                    empty to create an examination without a specific time.
                </p>

                <div class="form-group">
                    <label for="maximum_marks">Maximum Marks</label>

                    <input
                        type="number"
                        id="maximum_marks"
                        name="maximum_marks"
                        value="{{ \App\Support\FormInput::scalar('maximum_marks', '100.00') }}"
                        min="0.01"
                        max="999999.99"
                        step="0.01"
                        required
                    >
                </div>

                <div class="form-group">
                    <label for="pass_marks">Pass Marks</label>

                    <input
                        type="number"
                        id="pass_marks"
                        name="pass_marks"
                        value="{{ \App\Support\FormInput::scalar('pass_marks', '40.00') }}"
                        min="0"
                        max="999999.99"
                        step="0.01"
                    >
                </div>

                <div class="form-group">
                    <label for="description">Description</label>

                    <textarea
                        id="description"
                        name="description"
                        rows="4"
                        maxlength="5000"
                    >{{ \App\Support\FormInput::scalar('description') }}</textarea>
                </div>

                <div class="form-actions">
                    <button type="submit" class="students-page__button">
                        Create Examination
                    </button>

                    <a href="{{ route('examinations.index') }}">
                        Cancel
                    </a>
                </div>

            </form>

        @endif

    </main>

</body>
</html>