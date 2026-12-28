document.addEventListener('DOMContentLoaded', function () {

            const classSelect = document.getElementById('academic_class_id');
            const subjectSelect = document.getElementById('subject_id');

            if (!classSelect?.hasAttribute('data-teaching-class') || !subjectSelect) {
                return;
            }

            function updateSubjects() {

                const selectedClassId = classSelect.value;

                let hasSubjects = false;
                let selectedSubjectAvailable = false;

                Array.from(subjectSelect.options).forEach(function (option) {

                    if (!option.dataset.classId) {
                        return;
                    }

                    const belongsToSelectedClass =
                        option.dataset.classId === selectedClassId;

                    option.hidden = !belongsToSelectedClass;
                    option.disabled = !belongsToSelectedClass;

                    if (belongsToSelectedClass) {
                        hasSubjects = true;

                        if (option.selected) {
                            selectedSubjectAvailable = true;
                        }
                    }

                });

                subjectSelect.disabled = !selectedClassId || !hasSubjects;

                if (!selectedClassId) {

                    subjectSelect.options[0].text =
                        'Select an academic class first';

                    subjectSelect.value = '';

                } else if (!hasSubjects) {

                    subjectSelect.options[0].text =
                        'No subjects assigned to this class';

                    subjectSelect.value = '';

                } else {

                    subjectSelect.options[0].text = 'Select a subject';

                    if (!selectedSubjectAvailable) {
                        subjectSelect.value = '';
                    }

                }

            }

            classSelect.addEventListener('change', updateSubjects);

            updateSubjects();

        });
