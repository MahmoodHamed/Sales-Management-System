<?php
require_once '../includes/config.php';
require_once '../includes/db.php';
session_start();
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);

error_reporting(E_ALL);

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    header('Location: ../index.php');
    exit;
}

$conn = dbConnect();

// تنفيذ العمليات حسب POST
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if ($_POST['action'] === 'delete_expense' && isset($_POST['expense_id'])) {
        $stmt = $conn->prepare("DELETE FROM expenses WHERE id = ?");
        $stmt->bind_param("i", $_POST['expense_id']);
        $stmt->execute();
        header('Location: admin_expenses.php?success=2');
        exit;

    } elseif ($_POST['action'] === 'edit_expense' && isset($_POST['expense_id'])) {
        $category = ($_POST['category'] === 'أخرى' && !empty($_POST['other_category']))
            ? $_POST['other_category'] : $_POST['category'];
        $stmt = $conn->prepare("UPDATE expenses SET description=?, amount=?, category=? WHERE id=?");
        $stmt->bind_param("sdsi", $_POST['description'], $_POST['amount'], $category, $_POST['expense_id']);
        $stmt->execute();
        header('Location: admin_expenses.php?success=3');
        exit;

    } elseif ($_POST['action'] === 'add_expense') {
        $category = ($_POST['category'] === 'أخرى' && !empty($_POST['other_category']))
            ? $_POST['other_category'] : $_POST['category'];
        $date = date('Y-m-d');
        $stmt = $conn->prepare("INSERT INTO expenses (description, amount, date, category) VALUES (?, ?, ?, ?)");
        $stmt->bind_param("sdss", $_POST['description'], $_POST['amount'], $date, $category);
        $stmt->execute();
        header('Location: admin_expenses.php?success=1');
        exit;
    }
}

// قراءة المصاريف وترتيبها حسب التاريخ
$expensesByDate = [];
$result = $conn->query("SELECT * FROM expenses ORDER BY date DESC");
while ($expense = $result->fetch_assoc()) {
    $date = $expense['date'];
    if (!isset($expensesByDate[$date])) {
        $expensesByDate[$date] = [];
    }
    $expensesByDate[$date][] = $expense;
}
?>


<!DOCTYPE html>
<html dir="rtl" lang="ar">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>إدارة المصاريف</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/admin_expenses.css">
</head>
<body>
    <div class="page-header">
        <div class="container">
            <h1 class="text-center mb-0">إدارة المصاريف اليومية</h1>
        </div>
    </div>

    <div class="container">
        <!-- ملخص المصاريف -->
        <div class="row mb-4">
            <div class="col-md-3">
                <div class="stat-card text-center">
                    <i class="fas fa-calendar-day"></i>
                    <h3 class="mb-2"><?php 
                        $todayExpenses = array_sum(array_column($expensesByDate[date('Y-m-d')] ?? [], 'amount'));
                        echo formatIQD($todayExpenses);
                    ?></h3>
                    <p class="text-muted mb-0">مصاريف اليوم</p>
                </div>
            </div>
            <div class="col-md-3">
                <div class="stat-card text-center">
                    <i class="fas fa-calendar-week"></i>
                    <h3 class="mb-2"><?php 
                        $weekExpenses = 0;
                        $weekStart = date('Y-m-d', strtotime('-7 days'));
                        foreach ($expensesByDate as $date => $expenses) {
                            if ($date >= $weekStart) {
                                $weekExpenses += array_sum(array_column($expenses, 'amount'));
                            }
                        }
                        echo formatIQD($weekExpenses);
                    ?></h3>
                    <p class="text-muted mb-0">مصاريف الأسبوع</p>
                </div>
            </div>
            <div class="col-md-3">
                <div class="stat-card text-center">
                    <i class="fas fa-calendar-alt"></i>
                    <h3 class="mb-2"><?php 
                        $monthExpenses = 0;
                        $monthStart = date('Y-m-01');
                        foreach ($expensesByDate as $date => $expenses) {
                            if ($date >= $monthStart) {
                                $monthExpenses += array_sum(array_column($expenses, 'amount'));
                            }
                        }
                        echo formatIQD($monthExpenses);
                    ?></h3>
                    <p class="text-muted mb-0">مصاريف الشهر</p>
                </div>
            </div>
            <div class="col-md-3">
                <div class="stat-card text-center">
                    <i class="fas fa-chart-pie"></i>
                    <h3 class="mb-2"><?php 
                        $categories = [];
                            foreach ($expensesByDate as $dayExpenses) {
                                foreach ($dayExpenses as $expense) {
                                    $category = $expense['category'];
                                    if (!isset($categories[$category])) {
                                        $categories[$category] = 0;
                                    }
                                    $categories[$category]++;
                                }
                            }
                            
                        echo count($categories);
                    ?></h3>
                    <p class="text-muted mb-0">أنواع المصاريف</p>
                </div>
            </div>
        </div>

        <div class="row">
            <div class="col-md-8">
                <!-- جدول المصاريف -->
                <div class="card">
                    <div class="card-header">
                        <h5 class="card-title"><i class="fas fa-history"></i> سجل المصاريف</h5>
                    </div>
                    <?php if (isset($_GET['success'])): ?>
                        <div class="alert alert-success alert-dismissible fade show m-3" role="alert">
                            <?php
                            switch ($_GET['success']) {
                                case '1':
                                    echo 'تم إضافة المصروف بنجاح';
                                    break;
                                case '2':
                                    echo 'تم حذف المصروف بنجاح';
                                    break;
                                case '3':
                                    echo 'تم تحديث المصروف بنجاح';
                                    break;
                            }
                            ?>
                            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                        </div>
                    <?php endif; ?>
                    <div class="card-body">
                        <?php foreach ($expensesByDate as $date => $dayExpenses): ?>
                        <div class="date-header mb-3">
                            <h6 class="d-flex align-items-center gap-2 mb-0">
                                <i class="fas fa-calendar-day"></i>
                                <span>تاريخ:</span>
                                <span class="text-primary"><?php echo htmlspecialchars($date); ?></span>
                            </h6>
                        </div>
                        <div class="table-responsive mb-4">
                            <table class="table table-hover">
                                <thead>
                                    <tr>
                                        <th>الوصف</th>
                                        <th>التصنيف</th>
                                        <th>المبلغ</th>
                                        <th>الإجراءات</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($dayExpenses as $expense): ?>
                                <tr>
                                    <td class="description-cell">
                                        <?php echo htmlspecialchars($expense['description']); ?>
                                    </td>
                                    <td style="font-weight: 600;"><?php echo htmlspecialchars($expense['category']); ?></td>
                                    <td class="amount-cell"><?php echo formatIQD($expense['amount']); ?></td>
                                    <td>
                                        <div class="btn-group">
                                            <button type="button" class="btn btn-sm btn-info" data-bs-toggle="modal" data-bs-target="#viewModal<?php echo $expense['id']; ?>">
                                                معاينة
                                            </button>
                                            <button type="button" class="btn btn-sm btn-warning" data-bs-toggle="modal" data-bs-target="#editModal<?php echo $expense['id']; ?>">
                                                تعديل
                                            </button>
                                            <button type="button" class="btn btn-sm btn-danger" data-bs-toggle="modal" data-bs-target="#deleteModal<?php echo $expense['id']; ?>">
                                                حذف
                                            </button>
                                        </div>

                                        <!-- View Modal -->
                                        <div class="modal fade" id="viewModal<?php echo $expense['id']; ?>" tabindex="-1">
                                            <div class="modal-dialog">
                                                <div class="modal-content">
                                                    <div class="modal-header">
                                                        <h5 class="modal-title">تفاصيل المصروف</h5>
                                                        <button type="button" class="btn-close ms-0 me-2" data-bs-dismiss="modal"></button>
                                                    </div>
                                                    <div class="modal-body">
                                                        <div class="mb-3">
                                                            <strong>التصنيف:</strong> <?php echo $expense['category']; ?>
                                                        </div>
                                                        <div class="mb-3">
                                                            <strong>الوصف:</strong> <?php echo $expense['description']; ?>
                                                        </div>
                                                        <div class="mb-3">
                                                            <strong>المبلغ:</strong> <?php echo formatIQD($expense['amount']); ?>
                                                        </div>
                                                        <div>
                                                            <strong>التاريخ:</strong> <?php echo $expense['date']; ?>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>

                                        <!-- Edit Modal -->
                                        <div class="modal fade" id="editModal<?php echo $expense['id']; ?>" tabindex="-1">
                                            <div class="modal-dialog">
                                                <div class="modal-content">
                                                    <div class="modal-header">
                                                        <h5 class="modal-title">تعديل المصروف</h5>
                                                        <button type="button" class="btn-close ms-0 me-2" data-bs-dismiss="modal"></button>
                                                    </div>
                                                    <form method="POST">
                                                        <input type="hidden" name="action" value="edit_expense">
                                                        <input type="hidden" name="expense_id" value="<?php echo $expense['id']; ?>">
                                                        <div class="modal-body">
                                                            <div class="mb-3">
                                                                <label class="form-label">التصنيف</label>
                                                                <select name="category" class="form-control edit-category-select" onchange="toggleOtherCategoryEdit(this)" required>
                                                                    <?php
                                                                    $categories = ['إيجار', 'كهرباء', 'ماء', 'رواتب', 'صيانة', 'طعام', 'مشروبات غازية', 'ترويج', 'أخرى'];
                                                                    foreach ($categories as $cat) {
                                                                        $selected = ($cat === $expense['category'] || ($cat === 'أخرى' && !in_array($expense['category'], $categories))) ? 'selected' : '';
                                                                        echo "<option value=\"$cat\" $selected>$cat</option>";
                                                                    }
                                                                    ?>
                                                                </select>
                                                                <div class="other-category-div mt-2" style="display: <?php echo (!in_array($expense['category'], $categories)) ? 'block' : 'none'; ?>">
                                                                    <input type="text" name="other_category" class="form-control" value="<?php echo (!in_array($expense['category'], $categories)) ? $expense['category'] : ''; ?>" placeholder="اكتب التصنيف هنا">
                                                                </div>
                                                            </div>
                                                            <div class="mb-3">
                                                                <label class="form-label">الوصف</label>
                                                                <textarea name="description" class="form-control" required rows="3"><?php echo $expense['description']; ?></textarea>
                                                            </div>
                                                            <div class="mb-3">
                                                                <label class="form-label">المبلغ</label>
                                                                <input type="number" step="1" name="amount" class="form-control" required value="<?php echo $expense['amount']; ?>">
                                                            </div>
                                                        </div>
                                                        <div class="modal-footer">
                                                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إلغاء</button>
                                                            <button type="submit" class="btn btn-primary">حفظ التغييرات</button>
                                                        </div>
                                                    </form>
                                                </div>
                                            </div>
                                        </div>

                                        <!-- Delete Modal -->
                                        <div class="modal fade" id="deleteModal<?php echo $expense['id']; ?>" tabindex="-1">
                                            <div class="modal-dialog">
                                                <div class="modal-content">
                                                    <div class="modal-header">
                                                        <h5 class="modal-title">تأكيد الحذف</h5>
                                                        <button type="button" class="btn-close ms-0 me-2" data-bs-dismiss="modal"></button>
                                                    </div>
                                                    <div class="modal-body">
                                                        <p>هل أنت متأكد من حذف هذا المصروف؟</p>
                                                        <div class="alert alert-warning">
                                                            <strong>التصنيف:</strong> <?php echo $expense['category']; ?><br>
                                                            <strong>المبلغ:</strong> <?php echo formatIQD($expense['amount']); ?><br>
                                                            <strong>التاريخ:</strong> <?php echo $expense['date']; ?>
                                                        </div>
                                                    </div>
                                                    <div class="modal-footer">
                                                        <form method="POST">
                                                            <input type="hidden" name="action" value="delete_expense">
                                                            <input type="hidden" name="expense_id" value="<?php echo $expense['id']; ?>">
                                                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إلغاء</button>
                                                            <button type="submit" class="btn btn-danger">تأكيد الحذف</button>
                                                        </form>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                                <tr class="table-info">
                                    <td colspan="3"><strong>مجموع اليوم</strong></td>
                                    <td class="amount-cell"><strong>
                                        <?php 
                                        echo formatIQD(array_sum(array_column($dayExpenses, 'amount')));
                                        ?>
                                    </strong></td>
                                </tr>
                            </tbody>
                        </table>
                                            ?>
                                        </strong></td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
            
            <div class="col-md-4">
                <!-- نموذج إضافة مصروف -->
                <div class="card">
                    <div class="card-header">
                        <h5 class="card-title"><i class="fas fa-plus-circle"></i> إضافة مصروف جديد</h5>
                    </div>
                    <div class="card-body">
                        <form method="POST">
                            <input type="hidden" name="action" value="add_expense">
                            
                            <div class="mb-3">
                                <label class="form-label d-flex align-items-center gap-2">
                                    <i class="fas fa-calendar"></i>
                                    <span>التاريخ</span>
                                </label>
                                <input type="date" class="form-control" value="<?php echo (new DateTime())->format('Y-m-d'); ?>" readonly> 
                            </div>
                            
                            <div class="mb-3">
                                <label class="form-label d-flex align-items-center gap-2">
                                    <i class="fas fa-tag"></i>
                                    <span>التصنيف</span>
                                </label>
                                <select name="category" class="form-control" id="categorySelect" onchange="toggleOtherCategory()" required>
                                    <option value="إيجار">إيجار</option>
                                    <option value="كهرباء">كهرباء</option>
                                    <option value="ماء">ماء</option>
                                    <option value="رواتب">رواتب</option>
                                    <option value="صيانة">صيانة</option>
                                    <option value="طعام">طعام</option>
                                    <option value="مشروبات غازية">مشروبات غازية</option>
                                    <option value="ترويج">ترويج</option>
                                    <option value="أخرى">أخرى</option>
                                </select>
                                <div id="otherCategoryDiv" class="mt-2" style="display: none;">
                                    <input type="text" name="other_category" id="otherCategory" class="form-control" placeholder="اكتب التصنيف هنا">
                                </div>
                            </div>
                            
                            <div class="mb-3">
                                <label class="form-label d-flex align-items-center gap-2">
                                    <i class="fas fa-align-left"></i>
                                    <span>الوصف</span>
                                </label>
                                <textarea name="description" class="form-control" required rows="3"></textarea>
                            </div>
                            
                            <div class="mb-3">
                                <label class="form-label d-flex align-items-center gap-2">
                                    <i class="fas fa-money-bill-wave"></i>
                                    <span>المبلغ</span>
                                </label>
                                <input type="number" step="1" name="amount" class="form-control" required placeholder="المبلغ بالدينار العراقي">
                            </div>
                            
                            <button type="submit" class="btn btn-primary w-100 d-flex align-items-center justify-content-center gap-2">
                                <i class="fas fa-plus-circle"></i>
                                <span>إضافة المصروف</span>
                            </button>
                        </form>
                    </div>
                </div>
            </div>
        </div>
        
        <div class="mt-3">
            <a href="admin.php" class="btn btn-secondary d-inline-flex align-items-center gap-2">
                <i class="fas fa-arrow-right"></i>
                <span>عودة</span>
            </a>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        function toggleOtherCategoryEdit(selectElement) {
            const modalBody = selectElement.closest('.modal-body');
            const otherCategoryDiv = modalBody.querySelector('.other-category-div');
            const otherCategoryInput = modalBody.querySelector('input[name="other_category"]');
            
            if (selectElement.value === 'أخرى') {
                otherCategoryDiv.style.display = 'block';
                otherCategoryInput.required = true;
            } else {
                otherCategoryDiv.style.display = 'none';
                otherCategoryInput.required = false;
                otherCategoryInput.value = '';
            }
        }

        function toggleOtherCategory() {
            const categorySelect = document.getElementById('categorySelect');
            const otherCategoryDiv = document.getElementById('otherCategoryDiv');
            const otherCategory = document.getElementById('otherCategory');
            
            if (categorySelect.value === 'أخرى') {
                otherCategoryDiv.style.display = 'block';
                otherCategory.required = true;
            } else {
                otherCategoryDiv.style.display = 'none';
                otherCategory.required = false;
                otherCategory.value = '';
            }
        }
    </script>
</body>
</html>
