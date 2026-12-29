@inject('applicationSettings', 'App\Services\ApplicationSettingsService')

@php
    $notificationUnreadCount = auth()->user()?->unreadNotifications()->count() ?? 0;
@endphp

<a href="#main-content" class="app-skip-link">Skip to main content</a>

<nav class="app-navigation" aria-label="Main navigation">

    <a
        href="{{ route('dashboard') }}"
        class="app-navigation__brand"
    >
        {{ $applicationSettings->get(
            'institution_name',
            'Student Management System'
        ) }}
    </a>

    <div class="app-navigation__links">

        <a href="{{ route('dashboard') }}" @if (request()->routeIs('dashboard')) aria-current="page" @endif>
            Dashboard
        </a>

        <a href="{{ route('students.index') }}" @if (request()->routeIs('students.index')) aria-current="page" @endif>
            Students
        </a>

        @can('viewAny', \App\Models\Teacher::class)
            <a href="{{ route('teachers.index') }}" @if (request()->routeIs('teachers.index')) aria-current="page" @endif>
                Teachers
            </a>
        @endcan

        @can('viewAny', \App\Models\StudentEnrollment::class)
            <a href="{{ route('student-enrollments.index') }}" @if (request()->routeIs('student-enrollments.index')) aria-current="page" @endif>
                Enrollments
            </a>
        @endcan

        @can('viewAny', \App\Models\AttendanceSession::class)
            <a href="{{ route('attendance-sessions.index') }}" @if (request()->routeIs('attendance-sessions.index')) aria-current="page" @endif>
                Attendance
            </a>
        @endcan

        @can('viewAny', \App\Models\Examination::class)
            <a href="{{ route('examinations.index') }}" @if (request()->routeIs('examinations.index')) aria-current="page" @endif>
                Examinations
            </a>
        @endcan

        @can('viewAny', \App\Models\Student::class)
            <a href="{{ route('reports.index') }}" @if (request()->routeIs('reports.index')) aria-current="page" @endif>
                Reports
            </a>
        @endcan

        @can('viewAny', \App\Models\User::class)
            <a href="{{ route('users.index') }}" @if (request()->routeIs('users.index')) aria-current="page" @endif>
                Users
            </a>
        @endcan

        @can('viewAny', \App\Models\AuditLog::class)
            <a href="{{ route('audit-logs.index') }}" @if (request()->routeIs('audit-logs.index')) aria-current="page" @endif>
                Audit Logs
            </a>
        @endcan

        @can('viewArchived', \App\Models\Student::class)
            <a href="{{ route('students.archived') }}" @if (request()->routeIs('students.archived')) aria-current="page" @endif>
                Archived Students
            </a>
        @endcan

        @can('viewAny', \App\Models\AcademicYear::class)
            <a
                href="{{ route('academic-years.index') }}"
                @if (request()->routeIs('academic-years.*', 'academic-terms.*'))
                    aria-current="page"
                @endif
            >
                Academic Years
            </a>
        @endcan

        @can('viewAny', \App\Models\AcademicClass::class)
            <a href="{{ route('academic-classes.index') }}" @if (request()->routeIs('academic-classes.index')) aria-current="page" @endif>
                Classes
            </a>
        @endcan

        @can('viewAny', \App\Models\Subject::class)
            <a href="{{ route('subjects.index') }}" @if (request()->routeIs('subjects.index')) aria-current="page" @endif>
                Subjects
            </a>
        @endcan

        @can('viewAny', \App\Models\TimetableEntry::class)
            <a
                href="{{ route('timetables.index') }}"
                @if (request()->routeIs('timetables.*'))
                    aria-current="page"
                @endif
            >
                Timetables
            </a>
        @endcan

        @can('viewAny', \App\Models\ApplicationSetting::class)
            <a
                href="{{ route('settings.edit') }}"
                @if (request()->routeIs('settings.*'))
                    aria-current="page"
                @endif
            >
                Settings
            </a>
        @endcan

        <a href="{{ route('notifications.index') }}"
           aria-label="Notifications">

            <span aria-hidden="true">🔔</span>
            Notifications

            @if ($notificationUnreadCount > 0)
                <span class="app-navigation__notification-badge">
                    {{ $notificationUnreadCount > 99 ? '99+' : $notificationUnreadCount }}
                </span>
            @endif

        </a>

    </div>

    <div class="app-navigation__account">

        <span class="app-navigation__username">
            Welcome,
            <strong>{{ auth()->user()->name }}</strong>

            <span class="app-navigation__role">
                ({{ ucfirst(auth()->user()->role) }})
            </span>
        </span>

        <a
            href="{{ route('profile.edit') }}"
            class="app-navigation__profile"
            @if (request()->routeIs('profile.*'))
                aria-current="page"
            @endif
        >
            My Profile
        </a>

        <form action="{{ route('logout') }}" method="POST">
            @csrf

            <button type="submit" class="app-navigation__logout">
                Logout
            </button>
        </form>

    </div>

</nav>