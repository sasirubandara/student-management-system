<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>
        Examination Timetable | Student Management System
    </title>

    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>

<body>

    <x-authenticated-navigation />

    <main class="page-container students-page" id="main-content" tabindex="-1">

        <header class="page-header">
            <div>
                <h1>Examination Timetable</h1>

                <p>
                    {{ $academicClass->name }}
                    — Academic Year
                    {{ $academicClass->academic_year }}
                </p>
            </div>

            <a
                href="{{ route('examinations.index') }}"
                class="students-page__button"
            >
                Back to Examinations
            </a>
        </header>

        <section class="students-search-section">

            <form
                method="GET"
                action="{{ route(
                    'examinations.classes.timetable',
                    $academicClass
                ) }}"
            >
                <div class="form-group">
                    <label for="academic_term_id">
                        Academic Term
                    </label>

                    <select
                        id="academic_term_id"
                        name="academic_term_id"
                    >
                        <option value="">
                            All Academic Terms
                        </option>

                        @foreach ($terms as $term)
                            <option
                                value="{{ $term->id }}"
                                @selected(
                                    (string) $termId
                                        === (string) $term->id
                                )
                            >
                                {{ $term->academicYear->name }}
                                —
                                {{ $term->name }}
                            </option>
                        @endforeach
                    </select>
                </div>

                <button
                    type="submit"
                    class="students-page__button"
                >
                    View Timetable
                </button>

                <a
                    href="{{ route(
                        'examinations.classes.timetable',
                        $academicClass
                    ) }}"
                >
                    Clear Filter
                </a>
            </form>

            @if ($errors->any())
                <div class="alert alert-error" role="alert">
                    <ul>
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

        </section>

        <section class="page-section">

            <h2>Scheduled Examinations</h2>

            <p>
                Total:
                <strong>
                    {{ $examinations->count() }}
                </strong>
            </p>

            <div class="table-responsive">

                <table class="students-table">

                    <thead>
                        <tr>
                            <th scope="col">Date</th>
                            <th scope="col">Time</th>
                            <th scope="col">Examination</th>
                            <th scope="col">Subject</th>
                            <th scope="col">Teacher</th>
                            <th scope="col">Term</th>
                            <th scope="col">Details</th>
                        </tr>
                    </thead>

                    <tbody>

                        @forelse ($examinations as $examination)

                            <tr>
                                <td>
                                    {{ $examination->exam_date
                                        ->format('d M Y') }}
                                </td>

                                <td>
                                    {{ substr(
                                        $examination->start_time,
                                        0,
                                        5
                                    ) }}
                                    –
                                    {{ substr(
                                        $examination->end_time,
                                        0,
                                        5
                                    ) }}
                                </td>

                                <td>
                                    {{ $examination->title }}
                                </td>

                                <td>
                                    {{ $examination
                                        ->teachingAssignment
                                        ?->subject
                                        ?->name ?? 'Unavailable' }}
                                </td>

                                <td>
                                    {{ $examination
                                        ->teachingAssignment
                                        ?->teacher
                                        ?->first_name }}
                                    {{ $examination
                                        ->teachingAssignment
                                        ?->teacher
                                        ?->last_name }}
                                </td>

                                <td>
                                    {{ $examination
                                        ->academicTerm
                                        ?->name ?? 'Unavailable' }}
                                </td>

                                <td>
                                    <a
                                        href="{{ route(
                                            'examinations.show',
                                            $examination
                                        ) }}"
                                    >
                                        View
                                    </a>
                                </td>
                            </tr>

                        @empty

                            <tr>
                                <td colspan="7">
                                    No scheduled examinations found
                                    for this class and selected term.
                                </td>
                            </tr>

                        @endforelse

                    </tbody>

                </table>

            </div>

        </section>

    </main>

</body>

</html>