        function showEditForm(employee) {
            document.getElementById('editEmployeeId').value = employee.id;
            document.getElementById('editName').value = employee.name;
            document.getElementById('editPhone').value = employee.phone;
            document.getElementById('editPosition').value = employee.position;
            document.getElementById('editSalary').value = employee.salary;
            document.getElementById('editHireDate').value = employee.hire_date;

            // التحقق من المنصب إذا كان "أخرى"
            if (!['مدير', 'محاسب', 'بائع', 'موظف توصيل'].includes(employee.position)) {
                document.getElementById('editPosition').value = 'أخرى';
                document.getElementById('editOtherPosition').value = employee.position;
                document.getElementById('editOtherPositionDiv').style.display = 'block';
            }

            new bootstrap.Modal(document.getElementById('editEmployeeModal')).show();
        }

        function toggleOtherPositionEdit() {
            const positionSelect = document.getElementById('editPosition');
            const otherPositionDiv = document.getElementById('editOtherPositionDiv');
            const otherPosition = document.getElementById('editOtherPosition');
            
            if (positionSelect.value === 'أخرى') {
                otherPositionDiv.style.display = 'block';
                otherPosition.required = true;
            } else {
                otherPositionDiv.style.display = 'none';
                otherPosition.required = false;
                otherPosition.value = '';
            }
        }

        function updateNotesHistory(notes) {
            const notesHistory = document.getElementById('notesHistory');
            if (notes && notes.length > 0) {
                const notesHtml = notes.map(note => `
                    <div class="border-bottom pb-2 mb-2">
                        <div class="text-muted mb-1">
                            <small>بتاريخ ${note.date} الساعة ${note.time}</small>
                        </div>
                        <div class="note-content">${note.content}</div>
                    </div>
                `).reverse().join('');
                notesHistory.innerHTML = notesHtml;
            } else {
                notesHistory.innerHTML = '<p class="text-muted text-center">لا توجد ملاحظات بعد</p>';
            }
        }

        async function submitNote(event) {
            event.preventDefault();
            const form = event.target;
            const formData = new FormData(form);

            try {
                const response = await fetch('admin_employees.php', {
                    method: 'POST',
                    body: formData
                });
                const data = await response.json();
                
                if (data.success) {
                    document.getElementById('detailNotes').value = '';
                    updateNotesHistory(data.notes_history);
                }
            } catch (error) {
                console.error('Error:', error);
            }
            
            return false;
        }

        function showEmployeeDetails(employee) {
            document.getElementById('detailName').textContent = employee.name;
            document.getElementById('detailPhone').textContent = employee.phone;
            document.getElementById('detailPosition').textContent = employee.position;
            document.getElementById('detailSalary').textContent = formatIQD(employee.salary);
            document.getElementById('detailHireDate').textContent = employee.hire_date;
            document.getElementById('detailVacations').textContent = employee.vacations.length;
            document.getElementById('detailNotes').value = '';
            
            updateNotesHistory(employee.notes_history);
            document.getElementById('detailEmployeeId').value = employee.id;

            new bootstrap.Modal(document.getElementById('employeeDetailsModal')).show();
        }

        function formatIQD(amount) {
            return new Intl.NumberFormat('ar-IQ').format(amount) + ' د.ع';
        }

        function toggleOtherPosition() {
            const positionSelect = document.getElementById('positionSelect');
            const otherPositionDiv = document.getElementById('otherPositionDiv');
            const otherPosition = document.getElementById('otherPosition');
            
            if (positionSelect.value === 'أخرى') {
                otherPositionDiv.style.display = 'block';
                otherPosition.required = true;
            } else {
                otherPositionDiv.style.display = 'none';
                otherPosition.required = false;
                otherPosition.value = '';
            }
        }

               function showVacationForm(employeeId, employeeName) {
            document.getElementById('employeeId').value = employeeId;
            document.getElementById('employeeName').textContent = 'الموظف: ' + employeeName;
            new bootstrap.Modal(document.getElementById('vacationModal')).show();
        }
        function searchEmployees() {
            const searchInput = document.getElementById('employeeSearch').value.toLowerCase();
            const table = document.querySelector('table');
            const rows = table.getElementsByTagName('tr');

            for (let i = 1; i < rows.length; i++) {
                const row = rows[i];
                const cells = row.getElementsByTagName('td');
                let found = false;

                for (let j = 0; j < cells.length - 1; j++) {
                    const cellText = cells[j].textContent.toLowerCase();
                    if (cellText.includes(searchInput)) {
                        found = true;
                        break;
                    }
                }

                row.style.display = found ? '' : 'none';
            }
        }

        // Add animation classes to stats cards
        document.addEventListener('DOMContentLoaded', function() {
            const statsCards = document.querySelectorAll('.stats-card');
            statsCards.forEach((card, index) => {
                setTimeout(() => {
                    card.style.opacity = '1';
                    card.style.transform = 'translateY(0)';
                }, index * 100);
            });
        });