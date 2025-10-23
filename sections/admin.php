<?php
session_start();
require_once '../includes/config.php';
require_once '../includes/db.php';

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    header("Location: ../index.php");
    exit();
}

$conn = dbConnect();
$message = '';

// 👉 تنفيذ العمليات عند الإرسال
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    switch ($_POST['action']) {
        case 'add_item':
            $retail_price = (float)$_POST['retail_price'];
            $retail_price_two = !empty($_POST['retail_price_two']) ? (float)$_POST['retail_price_two'] : $retail_price * 2;
            $barcode = generateBarcode();

            $stmt = $conn->prepare("INSERT INTO items (barcode, name, quantity, wholesale_price, retail_price, retail_price_two, wholesale_sale_price, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, NOW())");
            $stmt->bind_param("ssidddd", $barcode, $_POST['name'], $_POST['quantity'], $_POST['wholesale_price'], $retail_price, $retail_price_two, $_POST['wholesale_sale_price']);
            $stmt->execute();
            $stmt->close();

            $message = 'تمت إضافة المنتج بنجاح';
            break;

        case 'edit_item':
            $retail_price = (float)$_POST['retail_price'];
            $retail_price_two = !empty($_POST['retail_price_two']) ? (float)$_POST['retail_price_two'] : $retail_price * 2;
            $barcode = $_POST['barcode'];

            $stmt = $conn->prepare("UPDATE items SET name = ?, quantity = ?, wholesale_price = ?, retail_price = ?, retail_price_two = ?, wholesale_sale_price = ? WHERE barcode = ?");
            $stmt->bind_param("sidddds", $_POST['name'], $_POST['quantity'], $_POST['wholesale_price'], $retail_price, $retail_price_two, $_POST['wholesale_sale_price'], $barcode);
            $stmt->execute();
            $stmt->close();

            $message = 'تم تحديث المنتج بنجاح';
            break;

        case 'delete_item':
            $barcode = $_POST['barcode'];
            $stmt = $conn->prepare("DELETE FROM items WHERE barcode = ?");
            $stmt->bind_param("s", $barcode);
            $stmt->execute();
            $stmt->close();

            $message = 'تم حذف المنتج بنجاح';
            break;
    }

    $conn->close();
    // إعادة التوجيه مع باراميتر success فقط عند الإضافة
    if ($_POST['action'] === 'add_item') {
        header('Location: admin.php?added=1');
        exit;
    } else {
        header('Location: admin.php?success=1&message=' . urlencode($message));
        exit;
    }
}

// 🎯 دالة تنسيق السعر
function formatPrice($price) {
    return number_format($price, 0, '.', ',') . ' د.ع';
}

// 📦 قراءة العناصر من قاعدة البيانات
$conn = dbConnect();
$items = []; // مصفوفة لاستقبال النتائج من قاعدة البيانات
$result = $conn->query("SELECT * FROM items ORDER BY id DESC");
while ($row = $result->fetch_assoc()) {
    $items[] = $row;
}

$result->close();
$conn->close();
?>


<!DOCTYPE html>
<html dir="rtl" lang="ar">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>لوحة الإدارة</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/jsbarcode@3.11.5/dist/JsBarcode.all.min.js"></script>
    <link rel="stylesheet" href="../assets/css/admin.css">

</head>
<body>
    <div class="page-header">
        <div class="container">
        <?php if (isset($_GET['added']) && $_GET['added'] == 1): ?>
        <div class="row justify-content-center mb-4">
            <div class="col-md-8">
                <div id="added-success-alert" class="alert alert-success shadow-lg text-center" style="font-size:1.2rem; border-radius:1rem; transition:opacity 0.5s;">
                    <i class="fas fa-check-circle fa-2x mb-2"></i><br>
                    <strong>تمت إضافة المنتج بنجاح!</strong><br>
                    يمكنك الآن معاينة المنتج أو إضافة منتج آخر.
                </div>
            </div>
        </div>
        <script>
        setTimeout(function() {
            var alert = document.getElementById('added-success-alert');
            if (alert) {
                alert.style.opacity = '0';
                setTimeout(function() { alert.style.display = 'none'; }, 500);
            }
        }, 1000);
        </script>
        <?php endif; ?>
            <h1 class="text-center mb-0">لوحة الإدارة</h1>
        </div>
    </div>

    <div class="container">
        <!-- إحصائيات سريعة -->
        <div class="row mb-4">
            <div class="col-md-3">
                <div class="stat-card text-center">
                    <i class="fas fa-box"></i>
                    <h3 class="mb-2"><?php echo count($items); ?></h3>
                    <p class="text-muted mb-0">إجمالي المنتجات</p>
                </div>
            </div>
            <div class="col-md-3">
                <div class="stat-card text-center">
                    <i class="fas fa-warehouse"></i>
                    <h3 class="mb-2"><?php 
                        $totalQuantity = 0;
                        foreach ($items as $item) {
                            $totalQuantity += $item['quantity'];
                        }
                        echo $totalQuantity;
                    ?></h3>
                    <p class="text-muted mb-0">إجمالي المخزون</p>
                </div>
            </div>
            <div class="col-md-3">
                <div class="stat-card text-center">
                    <i class="fas fa-dollar-sign"></i>
                    <h3 class="mb-2"><?php 
                        $totalValue = 0;
                        foreach ($items as $item) {
                            $totalValue += $item['wholesale_price'] * $item['quantity'];
                        }
                        echo number_format($totalValue, 2);
                    ?></h3>
                    <p class="text-muted mb-0">قيمة المخزون</p>
                </div>
            </div>
            <div class="col-md-3">
                <div class="stat-card text-center">
                    <i class="fas fa-chart-line"></i>
                    <h3 class="mb-2"><?php 
                        $lowStock = 0;
                        foreach ($items as $item) {
                            if ($item['quantity'] < 10) $lowStock++;
                        }
                        echo $lowStock;
                    ?></h3>
                    <p class="text-muted mb-0">منتجات منخفضة</p>
                </div>
            </div>
        </div>
        
        <!-- أزرار التنقل -->
        <div class="nav-pills mb-4">
            <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#addItemModal">
                <i class="fas fa-plus"></i> إضافة منتج جديد
            </button>
            <a href="admin_expenses.php" class="btn btn-info">
                <i class="fas fa-coins"></i> المصاريف اليومية
            </a>
            <a href="admin_employees.php" class="btn btn-warning">
                <i class="fas fa-users"></i> إدارة الموظفين
            </a>
            <a href="admin_reports.php" class="btn btn-success">
                <i class="fas fa-chart-bar"></i> التقارير
            </a>
            <a href="../index.php" class="btn btn-secondary">
                <i class="fas fa-arrow-right"></i> عودة
            </a>
        </div>

        <!-- جدول المنتجات -->
        <div class="card">
            <div class="card-header">
                <h5 class="card-title">قائمة المنتجات</h5>
            </div>
            <div class="card-body">
                <div class="table-responsive">
                    <table class="table table-striped">
                        <thead>
                            <tr>
                                <th>الباركود</th>
                                <th>اسم المنتج</th>
                                <th>الكمية المتوفرة</th>
                                <th>سعر الشراء بالجملة</th>
                                <th>سعر البيع بالمفرد (قطعة)</th>
                                <th>سعر البيع بالمفرد (قطعتين)</th>
                                <th>سعر البيع بالجملة</th>
                                <th>تاريخ الإضافة</th>
                                <th>الإجراءات</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($items as $item): ?>
                            <tr>
                                <td>
                                    <div class="barcode-container">
                                        <div class="barcode-title"><?php echo htmlspecialchars($item['name']); ?></div>
                                        <svg class="barcode" data-barcode="<?php echo htmlspecialchars($item['barcode']); ?>"></svg>
                                        <button type="button" class="btn btn-sm btn-outline-primary mt-1" onclick="downloadBarcode('<?php echo htmlspecialchars($item['barcode']); ?>', '<?php echo htmlspecialchars($item['name']); ?>')">
                                            <i class="fas fa-download"></i>
                                        </button>
                                    </div>
                                </td>
                                <td><?php echo htmlspecialchars($item['name']); ?></td>
                                <td><?php echo htmlspecialchars($item['quantity']); ?></td>
                                <td><?php echo formatPrice($item['wholesale_price']); ?></td>
                                <td><?php echo formatPrice($item['retail_price']); ?></td>
                                <td><?php echo formatPrice($item['retail_price_two']); ?></td>
                                <td><?php echo formatPrice($item['wholesale_sale_price']); ?></td>
                                <td><?php echo htmlspecialchars($item['created_at']); ?></td>
                                <td>
                                    <button type="button" class="btn btn-sm btn-info" onclick="previewItem(<?php echo htmlspecialchars(json_encode($item)); ?>)">
                                        <i class="fas fa-eye"></i> معاينة
                                    </button>
                                    <button type="button" class="btn btn-sm btn-primary" onclick="editItem(<?php echo htmlspecialchars(json_encode($item)); ?>)">
                                        <i class="fas fa-edit"></i> تعديل
                                    </button>
                                    <button type="button" class="btn btn-sm btn-danger" onclick="deleteItem('<?php echo $item['barcode']; ?>')">
                                        <i class="fas fa-trash"></i> حذف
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

    <!-- نموذج إضافة منتج -->
    <div class="modal fade" id="addItemModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">إضافة منتج جديد</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <form method="POST">
                    <div class="modal-body">
                        <input type="hidden" name="action" value="add_item">
                        <div class="mb-3">
                            <label class="form-label">اسم المنتج</label>
                            <input type="text" name="name" class="form-control" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">الكمية</label>
                            <input type="number" name="quantity" class="form-control" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">سعر الشراء بالجملة</label>
                            <input type="number" step="0.01" name="wholesale_price" class="form-control" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">سعر البيع بالمفرد (قطعة واحدة)</label>
                            <input type="number" step="0.01" name="retail_price" class="form-control" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">سعر البيع بالمفرد (قطعتين)</label>
                            <input type="number" step="0.01" name="retail_price_two" class="form-control" placeholder="اتركه فارغاً لاستخدام ضعف سعر القطعة الواحدة">
                        </div>
                        <div class="mb-3">
                            <label class="form-label">سعر البيع بالجملة</label>
                            <input type="number" step="0.01" name="wholesale_sale_price" class="form-control" required>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إلغاء</button>
                        <button type="submit" class="btn btn-primary">حفظ</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- نموذج معاينة المنتج -->
    <div class="modal fade" id="previewItemModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">معاينة المنتج</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <div class="text-center mb-3">
                                <svg id="preview-barcode"></svg>
                            </div>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label class="form-label">اسم المنتج:</label>
                            <p id="preview-name" class="form-control-static"></p>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label class="form-label">الكمية المتوفرة:</label>
                            <p id="preview-quantity" class="form-control-static"></p>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label class="form-label">سعر الشراء بالجملة:</label>
                            <p id="preview-wholesale-price" class="form-control-static"></p>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label class="form-label">سعر البيع بالمفرد (قطعة):</label>
                            <p id="preview-retail-price" class="form-control-static"></p>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label class="form-label">سعر البيع بالمفرد (قطعتين):</label>
                            <p id="preview-retail-price-two" class="form-control-static"></p>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label class="form-label">سعر البيع بالجملة:</label>
                            <p id="preview-wholesale-sale-price" class="form-control-static"></p>
                        </div>
                        <div class="col-12 mb-3">
                            <label class="form-label">تاريخ الإضافة:</label>
                            <p id="preview-created-at" class="form-control-static"></p>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إغلاق</button>
                </div>
            </div>
        </div>
    </div>

    <!-- نموذج تعديل المنتج -->
    <div class="modal fade" id="editItemModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">تعديل المنتج</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <form id="editItemForm" method="POST">
                    <div class="modal-body">
                        <input type="hidden" name="action" value="edit_item">
                        <input type="hidden" name="barcode" id="edit-barcode">
                        <div class="mb-3">
                            <label class="form-label">اسم المنتج</label>
                            <input type="text" name="name" id="edit-name" class="form-control" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">الكمية المتوفرة</label>
                            <input type="number" name="quantity" id="edit-quantity" class="form-control" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">سعر الشراء بالجملة</label>
                            <input type="number" step="0.01" name="wholesale_price" id="edit-wholesale-price" class="form-control" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">سعر البيع بالمفرد (قطعة واحدة)</label>
                            <input type="number" step="0.01" name="retail_price" id="edit-retail-price" class="form-control" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">سعر البيع بالمفرد (قطعتين)</label>
                            <input type="number" step="0.01" name="retail_price_two" id="edit-retail-price-two" class="form-control" placeholder="اتركه فارغاً لاستخدام ضعف سعر القطعة الواحدة">
                        </div>
                        <div class="mb-3">
                            <label class="form-label">سعر البيع بالجملة</label>
                            <input type="number" step="0.01" name="wholesale_sale_price" id="edit-wholesale-sale-price" class="form-control" required>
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

    <!-- نموذج حذف المنتج -->
    <div class="modal fade" id="deleteItemModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">حذف المنتج</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <form id="deleteItemForm" method="POST">
                    <div class="modal-body">
                        <input type="hidden" name="action" value="delete_item">
                        <input type="hidden" name="barcode" id="delete-barcode">
                        <p>هل أنت متأكد من حذف هذا المنتج؟</p>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إلغاء</button>
                        <button type="submit" class="btn btn-danger">نعم، احذف المنتج</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/jsbarcode@3.11.5/dist/JsBarcode.all.min.js"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">

    <script src="../assets/js/admin.js"></script>
  
</body>
</html>