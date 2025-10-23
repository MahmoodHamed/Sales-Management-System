<?php
require_once '../includes/config.php';
require_once '../includes/db.php';
session_start();

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    header('Location: ../index.php');
    exit;
}

$conn = dbConnect();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {

    // إضافة موظف جديد
    if ($_POST['action'] === 'add_employee') {
        $name = $_POST['name'];
        $phone = $_POST['phone'];
        $position = ($_POST['position'] === 'أخرى') ? $_POST['other_position'] : $_POST['position'];
        $salary = (float)$_POST['salary'];
        $hire_date = $_POST['hire_date'];

        $stmt = $conn->prepare("INSERT INTO employees (name, phone, position, salary, hire_date) VALUES (?, ?, ?, ?, ?)");
        $stmt->bind_param("sssds", $name, $phone, $position, $salary, $hire_date);
        $stmt->execute();

        header('Location: admin_employees.php?success=1');
        exit;
    }

    // تعديل موظف
    if ($_POST['action'] === 'edit_employee') {
        $id = (int)$_POST['employee_id'];
        $name = $_POST['name'];
        $phone = $_POST['phone'];
        $position = ($_POST['position'] === 'أخرى') ? $_POST['other_position'] : $_POST['position'];
        $salary = (float)$_POST['salary'];
        $hire_date = $_POST['hire_date'];

        $stmt = $conn->prepare("UPDATE employees SET name=?, phone=?, position=?, salary=?, hire_date=? WHERE id=?");
        $stmt->bind_param("sssdsi", $name, $phone, $position, $salary, $hire_date, $id);
        $stmt->execute();

        header('Location: admin_employees.php?success=4');
        exit;
    }

    // إضافة ملاحظة
    if ($_POST['action'] === 'update_notes') {
        $id = (int)$_POST['employee_id'];
        $note = $_POST['notes'];
        $date = date('Y-m-d');
        $time = date('H:i');

        $stmt = $conn->prepare("INSERT INTO employee_notes (employee_id, content, note_date, note_time) VALUES (?, ?, ?, ?)");
        $stmt->bind_param("isss", $id, $note, $date, $time);
        $stmt->execute();

        $response = ['success' => true, 'note' => ['content' => $note, 'date' => $date, 'time' => $time]];
        header('Content-Type: application/json');
        echo json_encode($response);
        exit;
    }

    // إضافة إجازة
    if ($_POST['action'] === 'add_vacation') {
        $id = (int)$_POST['employee_id'];
        $start = $_POST['start_date'];
        $end = $_POST['end_date'];
        $type = $_POST['vacation_type'];
        $notes = $_POST['notes'];

        $stmt = $conn->prepare("INSERT INTO employee_vacations (employee_id, start_date, end_date, type, notes) VALUES (?, ?, ?, ?, ?)");
        $stmt->bind_param("issss", $id, $start, $end, $type, $notes);
        $stmt->execute();

        header('Location: admin_employees.php?success=2');
        exit;
    }
}

// قراءة جميع الموظفين مع الإجازات والملاحظات
$employees = [];
$result = $conn->query("SELECT * FROM employees");
while ($row = $result->fetch_assoc()) {
    $row['vacations'] = [];
    $row['notes_history'] = [];

    $vacRes = $conn->query("SELECT * FROM employee_vacations WHERE employee_id = {$row['id']}");
    while ($v = $vacRes->fetch_assoc()) {
        $row['vacations'][] = $v;
    }

    $noteRes = $conn->query("SELECT * FROM employee_notes WHERE employee_id = {$row['id']} ORDER BY note_date DESC, note_time DESC");
    while ($n = $noteRes->fetch_assoc()) {
        $row['notes_history'][] = $n;
    }

    $employees[] = $row;
}
?>

<!DOCTYPE html>
<html dir="rtl" lang="ar">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>إدارة الموظفين</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link rel="stylesheet" href="../assets/css/admin_employees.css">
</head>
<body>
    <div class="container-fluid mt-4 px-4">
        <div class="mb-4">
            <h1 class="h3"><i class="fas fa-users me-2"></i>إدارة الموظفين</h1>
        </div>

        <!-- إحصائيات الموظفين -->
        <div class="row mb-4">
            <div class="col-md-3 mb-3">
                <div class="card stats-card h-100">
                    <div class="card-body text-center">
                        <i class="fas fa-users stats-icon"></i>
                        <h3><?php echo count($employees); ?></h3>
                        <p class="mb-0">إجمالي الموظفين</p>
                    </div>
                </div>
            </div>
            <div class="col-md-3 mb-3">
                <div class="card stats-card h-100">
                    <div class="card-body text-center">
                        <i class="fas fa-money-bill-wave stats-icon"></i>
                        <h3><?php 
                                $totalSalary = array_reduce($employees, function($carry, $employee) {
                                    return $carry + $employee['salary'];
                                }, 0);
                                echo number_format($totalSalary);
                                ?>
                                </h3>
                        <p class="mb-0">إجمالي الرواتب</p>
                    </div>
                </div>
            </div>
            <div class="col-md-3 mb-3">
                <div class="card stats-card h-100">
                    <div class="card-body text-center">
                        <i class="fas fa-calendar-alt stats-icon"></i>
                        <h3><?php 
                                $totalVacations = array_reduce($employees, function($carry, $employee) {
                                    return $carry + count($employee['vacations']);
                                }, 0);
                                echo $totalVacations;
                                ?>
                                </h3>
                        <p class="mb-0">إجمالي الإجازات</p>
                    </div>
                </div>
            </div>
            <div class="col-md-3 mb-3">
                <div class="card stats-card h-100">
                    <div class="card-body text-center">
                        <i class="fas fa-briefcase stats-icon"></i>
                        <h3><?php 
                            $positions = array_unique(array_map(function($employee) {
                                return $employee['position'];
                            }, $employees));
                            echo count($positions);

                        ?></h3>
                        <p class="mb-0">المناصب الوظيفية</p>
                    </div>
                </div>
            </div>
        </div>
        
        <div class="row">
            <div class="col-md-8">
                <!-- جدول الموظفين -->
                <div class="card">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <h5 class="card-title mb-0"><i class="fas fa-list me-2"></i>قائمة الموظفين</h5>
                        <div class="input-group" style="width: 300px;">
                            <span class="input-group-text"><i class="fas fa-search"></i></span>
                            <input type="text" class="form-control" id="employeeSearch" placeholder="بحث عن موظف..." onkeyup="searchEmployees()">
                        </div>
                    </div>
                    <div class="card-body">
                        <div class="table-responsive">
                            <table class="table table-hover">
                                <thead>
                                    <tr>
                                        <th>الاسم</th>
                                        <th>المنصب</th>
                                        <th>الراتب</th>
                                        <th>تاريخ التعيين</th>
                                        <th>الإجازات</th>
                                        <th>إجراءات</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($employees as $employee): ?>
                                    <tr>
                                        <td><?php echo htmlspecialchars($employee['name']); ?></td>
                                        <td><?php echo htmlspecialchars($employee['position']); ?></td>
                                        <td><?php echo formatIQD($employee['salary']); ?></td>
                                        <td><?php echo htmlspecialchars($employee['hire_date']); ?></td>
                                        <td><?php echo count($employee['vacations']); ?> إجازة</td>
                                        <td>
                                            <button class="btn btn-sm btn-outline-success" onclick="showVacationForm(<?php echo $employee['id']; ?>, '<?php echo htmlspecialchars($employee['name']); ?>')">
                                                إضافة إجازة
                                            </button>
                                            <button class="btn btn-sm btn-outline-primary me-1" onclick="showEmployeeDetails(<?php echo htmlspecialchars(json_encode($employee)); ?>)">
                                                معاينة
                                            </button>
                                            <button type="button" class="btn btn-warning btn-sm" onclick="showEditForm(<?php echo htmlspecialchars(json_encode($employee)); ?>)">
                                                تعديل
                                            </button>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
            
            <div class="col-md-4">
                <!-- نموذج إضافة موظف -->
                <div class="card">
                    <div class="card-header">
                        <h5 class="card-title">إضافة موظف جديد</h5>
                    </div>
                    <div class="card-body">
                        <form method="POST">
                            <input type="hidden" name="action" value="add_employee">
                            
                            <div class="mb-3">
                                <label class="form-label">اسم الموظف</label>
                                <input type="text" name="name" class="form-control" required>
                            </div>
                            
                            <div class="mb-3">
                                <label class="form-label">رقم الهاتف</label>
                                <input type="tel" name="phone" class="form-control" required>
                            </div>
                            
                            <div class="mb-3">
                                <label class="form-label">المنصب</label>
                                <select name="position" class="form-control" id="positionSelect" onchange="toggleOtherPosition()" required>
                                    <option value="مدير">مدير</option>
                                    <option value="محاسب">محاسب</option>
                                    <option value="بائع">بائع</option>
                                    <option value="موظف توصيل">موظف توصيل</option>
                                    <option value="أخرى">أخرى</option>
                                </select>
                                <div id="otherPositionDiv" class="mt-2" style="display: none;">
                                    <input type="text" name="other_position" id="otherPosition" class="form-control" placeholder="اكتب المنصب هنا">
                                </div>
                            </div>
                            
                            <div class="mb-3">
                                <label class="form-label">الراتب</label>
                                <input type="number" step="1" name="salary" class="form-control" required placeholder="الراتب بالدينار العراقي">
                            </div>
                            
                            <div class="mb-3">
                                <label class="form-label">تاريخ التعيين</label>
                                <input type="date" name="hire_date" class="form-control" required>
                            </div>
                            
                            <button type="submit" class="btn btn-primary w-100">إضافة الموظف</button>
                        </form>
                    </div>
                </div>
            </div>
        </div>
        
        <!-- نموذج إضافة إجازة -->
        <div class="modal fade" id="vacationModal" tabindex="-1">
            <div class="modal-dialog">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title">إضافة إجازة</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <form method="POST">
                        <div class="modal-body">
                            <input type="hidden" name="action" value="add_vacation">
                            <input type="hidden" name="employee_id" id="employeeId">
                            
                            <p id="employeeName" class="mb-3"></p>
                            
                            <div class="mb-3">
                                <label class="form-label">نوع الإجازة</label>
                                <select name="vacation_type" class="form-control" required>
                                    <option value="سنوية">سنوية</option>
                                    <option value="مرضية">مرضية</option>
                                    <option value="طارئة">طارئة</option>
                                </select>
                            </div>
                            
                            <div class="mb-3">
                                <label class="form-label">تاريخ البداية</label>
                                <input type="date" name="start_date" class="form-control" required>
                            </div>
                            
                            <div class="mb-3">
                                <label class="form-label">تاريخ النهاية</label>
                                <input type="date" name="end_date" class="form-control" required>
                            </div>
                            
                            <div class="mb-3">
                                <label class="form-label">ملاحظات</label>
                                <textarea name="notes" class="form-control" rows="3"></textarea>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="submit" class="btn btn-primary">حفظ</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
        
        <div class="mt-3">
            <a href="admin.php" class="btn btn-secondary">عودة</a>
        </div>
    </div>

    <!-- نافذة معاينة الموظف -->
    <div class="modal fade" id="employeeDetailsModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">تفاصيل الموظف</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="row mb-3">
                        <div class="col-md-6">
                            <p><strong>الاسم:</strong> <span id="detailName"></span></p>
                            <p><strong>الهاتف:</strong> <span id="detailPhone"></span></p>
                            <p><strong>المنصب:</strong> <span id="detailPosition"></span></p>
                        </div>
                        <div class="col-md-6">
                            <p><strong>الراتب:</strong> <span id="detailSalary"></span></p>
                            <p><strong>تاريخ التوظيف:</strong> <span id="detailHireDate"></span></p>
                            <p><strong>عدد الإجازات:</strong> <span id="detailVacations"></span></p>
                        </div>
                    </div>

                    <form id="notesForm" onsubmit="return submitNote(event)">
                        <input type="hidden" name="action" value="update_notes">
                        <input type="hidden" name="employee_id" id="detailEmployeeId">
                        <div class="mb-3">
                            <label class="form-label">إضافة ملاحظة جديدة</label>
                            <textarea name="notes" id="detailNotes" class="form-control" rows="3" placeholder="اكتب الملاحظات هنا" required></textarea>
                        </div>
                        <button type="submit" class="btn btn-primary mb-3">حفظ الملاحظة</button>
                    </form>

                    <div class="card">
                        <div class="card-header">
                            <h6 class="mb-0">سجل الملاحظات</h6>
                        </div>
                        <div class="card-body" id="notesHistory">
                            <!-- سيتم ملء هذا الجزء بواسطة JavaScript -->
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- نافذة تعديل الموظف -->
    <div class="modal fade" id="editEmployeeModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">تعديل بيانات الموظف</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <form action="admin_employees.php" method="POST">
                        <input type="hidden" name="action" value="edit_employee">
                        <input type="hidden" name="employee_id" id="editEmployeeId">
                        
                        <div class="mb-3">
                            <label class="form-label">الاسم</label>
                            <input type="text" name="name" id="editName" class="form-control" required>
                        </div>
                        
                        <div class="mb-3">
                            <label class="form-label">رقم الهاتف</label>
                            <input type="text" name="phone" id="editPhone" class="form-control" required>
                        </div>
                        
                        <div class="mb-3">
                            <label class="form-label">المنصب</label>
                            <select name="position" id="editPosition" class="form-control" onchange="toggleOtherPositionEdit()" required>
                                <option value="مدير">مدير</option>
                                <option value="محاسب">محاسب</option>
                                <option value="بائع">بائع</option>
                                <option value="موظف توصيل">موظف توصيل</option>
                                <option value="أخرى">أخرى</option>
                            </select>
                            <div id="editOtherPositionDiv" class="mt-2" style="display: none;">
                                <input type="text" name="other_position" id="editOtherPosition" class="form-control" placeholder="اكتب المنصب هنا">
                            </div>
                        </div>
                        
                        <div class="mb-3">
                            <label class="form-label">الراتب</label>
                            <input type="number" name="salary" id="editSalary" class="form-control" required>
                        </div>
                        
                        <div class="mb-3">
                            <label class="form-label">تاريخ التوظيف</label>
                            <input type="date" name="hire_date" id="editHireDate" class="form-control" required>
                        </div>
                        
                        <button type="submit" class="btn btn-primary">حفظ التعديلات</button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets/js/admin_employees.js"></script>
</body>
</html>
