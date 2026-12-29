<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Archived Students | Student Management System</title>

    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body>

    <x-authenticated-navigation />

    <main class="students-page" id="main-content" tabindex="-1">

        <!-- Page header -->
        <header class="students-page__header">
            <div>
                <h1>Archived Students</h1>
                <p>View and restore previously archived student records.</p>
            </div>

            <div class="students-page__header-actions">

                <a href="{{ route('students.index') }}"
                   class="students-page__button students-page__button--secondary">
                    Back to Students
                </a>

            </div>
        </header>

        <!-- Archived student count -->
        <section class="students-page__summary">
            <p>
                Total archived students:
                <strong>{{ $students->total() }}</strong>
            </p>
        </section>

        <!-- Archived students table or empty state -->
        @if ($students->isEmpty())

            <section class="students-page__empty">
                <h2>No Archived Students</h2>

                <p>
                    There are currently no archived student records.
                </p>

                <a href="{{ route('students.index') }}"
                   class="students-page__button">
                    View All Students
                </a>
            </section>

        @else

            <div class="students-page__table-wrapper" role="region" aria-label="Archived student records" tabindex="0">

                <table class="students-table">

                    <thead>
                        <tr>
                            <th scope="col">Student Number</th>
                            <th scope="col">Full Name</th>
                            <th scope="col">Email</th>
                            <th scope="col">Phone</th>
                            <th scope="col">Enrollment Date</th>
                            <th scope="col">Archived On</th>
                            <th scope="col">Action</th>
                        </tr>
                    </thead>

                    <tbody>

                        @foreach ($students as $student)

                            <tr>
                                <td>
                                    <strong>
                                        {{ $student->student_number }}
                                    </strong>
                                </td>

                                <td>
                                    {{ $student->first_name }}
                                    {{ $student->last_name }}
                                </td>

                                <td>
                                    {{ $student->email ?? '—' }}
                                </td>

                                <td>
                                    {{ $student->phone ?? '—' }}
                                </td>

                                <td>
                                    {{ $student->enrollment_date }}
                                </td>

                                <td>
                                    {{ $student->deleted_at?->format('d M Y, h:i A') ?? '—' }}
                                </td>

                                <td>

                                    @can('restore', $student)

                                        <form
                                            action="{{ route('students.restore', $student) }}"
                                            method="POST"
                                            data-confirm="Are you sure you want to restore this student?"
                                        >
                                            @csrf

                                            <button type="submit"
                                                    class="student-restore-button">
                                                Restore
                                            </button>
                                        </form>

                                    @endcan

                                </td>
                            </tr>

                        @endforeach

                    </tbody>

                </table>

            </div>

            <!-- Pagination -->
            <div class="students-page__pagination">
                {{ $students->links() }}
            </div>

        @endif

    </main>

</body>
</html>