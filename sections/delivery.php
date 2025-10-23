<?php

session_start();
require_once '../includes/config.php';
require_once '../includes/db.php';

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// Ensure $conn is always initialized
if (!isset($conn) || !$conn) {
    $conn = dbConnect();
}

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'delivery') {
    header('Location: ../index.php?error=role');
    exit;
}

date_default_timezone_set('Asia/Baghdad');

// ✅ إنشاء طلب توصيل جديد
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $_POST['action'] === 'create_delivery') {
    $data = json_decode($_POST['itemsData'], true);
    $delivery_area = $_POST['delivery_area'];
    $delivery_fee = (float)$data['deliveryFee'];
    $total = (float)$data['total'];
    $items = $data['items'];

    $conn->begin_transaction();
    try {
        // خصم الكميات من المخزون
        foreach ($items as $item) {
            $stmt = $conn->prepare("SELECT quantity FROM items WHERE barcode = ?");
            $stmt->bind_param("s", $item['barcode']);
            $stmt->execute();
            $stmt->bind_result($qty);
            $stmt->fetch();
            $stmt->close();

            if ($qty < $item['quantity']) {
                throw new Exception("كمية غير متوفرة للمنتج: " . $item['barcode']);
            }

            $stmt = $conn->prepare("UPDATE items SET quantity = quantity - ? WHERE barcode = ?");
            $stmt->bind_param("is", $item['quantity'], $item['barcode']);
            $stmt->execute();
            $stmt->close();
        }

        // إدخال بيانات الطلب
        $order_id = uniqid("del_");
        $date = date('Y-m-d H:i:s');
        $stmt = $conn->prepare("
            INSERT INTO delivery_orders (id, delivery_area, delivery_fee, total_price, date, status)
            VALUES (?, ?, ?, ?, ?, 'pending')
        ");
        $stmt->bind_param("ssdss", $order_id, $delivery_area, $delivery_fee, $total, $date);
        $stmt->execute();
        $stmt->close();

        // إنشاء سجل في sales أيضاً للتوافق مع نظام الرواجع
        $total_quantity = 0;
        foreach ($items as $item) {
            $total_quantity += $item['quantity'];
        }
        
        // توليد معرف آمن للمبيعة (استخدام timestamp بدلاً من substr)
        $sales_id = time() + rand(1000, 9999); // معرف فريد باستخدام الوقت + رقم عشوائي
        
        $sales_stmt = $conn->prepare("
            INSERT INTO sales (id, total_price, quantity, type, date, delivery_area, delivery_fee, notes, delivery_order_id)
            VALUES (?, ?, ?, 'delivery', ?, ?, ?, ?, ?)
        ");
        $notes = "Delivery Order: " . $order_id; // حفظ معرف الطلب للرجوع للخلفية القديمة
        // الترتيب: i (id), d (total_price), i (quantity), s (date), s (delivery_area), d (delivery_fee), s (notes), s (delivery_order_id)
        $sales_stmt->bind_param("idissdss", $sales_id, $total, $total_quantity, $date, $delivery_area, $delivery_fee, $notes, $order_id);
        $sales_stmt->execute();
        $sales_stmt->close();

        // إدخال المنتجات داخل الطلب
        foreach ($items as $item) {
            $stmt = $conn->prepare("
                INSERT INTO delivery_items (order_id, barcode, name, price, quantity)
                VALUES (?, ?, ?, ?, ?)
            ");
            $stmt->bind_param("sssdi", $order_id, $item['barcode'], $item['name'], $item['price'], $item['quantity']);
            $stmt->execute();
            $stmt->close();
            
            // إدخال تفاصيل المنتج في sale_items أيضاً للتوافق
            $sale_item_stmt = $conn->prepare("
                INSERT INTO sale_items (sale_id, barcode, name, quantity, price, sale_price)
                VALUES (?, ?, ?, ?, ?, ?)
            ");
            $sale_item_stmt->bind_param("issidd", $sales_id, $item['barcode'], $item['name'], $item['quantity'], $item['price'], $item['price']);
            $sale_item_stmt->execute();
            $sale_item_stmt->close();
        }

        $conn->commit();
        header('Location: delivery.php?success=1');
    } catch (Exception $e) {
        $conn->rollback();
        header('Location: delivery.php?error=' . urlencode($e->getMessage()));
    }
    exit;
}

// 🛠️ تعديل الطلب
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $_POST['action'] === 'update_order') {
    $order_id = $_POST['order_id'];
    $quantities = $_POST['quantities'];
    $items_data = $_POST['items'];
    $area = $_POST['edit_delivery_area'];

    $conn->begin_transaction();
    try {
        // استرجاع الكمية القديمة للمخزون
        $res = $conn->query("SELECT barcode, quantity FROM delivery_items WHERE order_id = '$order_id'");
        while ($row = $res->fetch_assoc()) {
            $conn->query("UPDATE items SET quantity = quantity + {$row['quantity']} WHERE barcode = '{$row['barcode']}'");
        }

        // حذف المنتجات القديمة
        $conn->query("DELETE FROM delivery_items WHERE order_id = '$order_id'");

        // حذف من sale_items أيضاً - تحسين الاستعلام
        $sales_to_delete = $conn->query("SELECT id FROM sales WHERE type = 'delivery' AND notes LIKE '%$order_id%'");
        while ($sale_row = $sales_to_delete->fetch_assoc()) {
            $conn->query("DELETE FROM sale_items WHERE sale_id = {$sale_row['id']}");
            $conn->query("DELETE FROM sales WHERE id = {$sale_row['id']}");
        }

        // إضافة المنتجات الجديدة وتحديث المخزون
        $total = 0;
        $total_quantity = 0;
        $new_sales_id = time() + rand(1000, 9999); // معرف جديد للمبيعة المحدثة
        
        foreach ($items_data as $index => $item) {
            $qty = (int)$quantities[$index];
            $price = (float)$item['price'];
            $total += $qty * $price;
            $total_quantity += $qty;

            // التحقق من توفر الكمية
            $check_qty = $conn->query("SELECT quantity FROM items WHERE barcode = '{$item['barcode']}'");
            $available_qty = $check_qty->fetch_assoc()['quantity'];
            if ($available_qty < $qty) {
                throw new Exception("كمية غير متوفرة للمنتج: " . $item['name']);
            }

            $conn->query("UPDATE items SET quantity = quantity - $qty WHERE barcode = '{$item['barcode']}'");

            $stmt = $conn->prepare("
                INSERT INTO delivery_items (order_id, barcode, name, price, quantity)
                VALUES (?, ?, ?, ?, ?)
            ");
            $stmt->bind_param("sssdi", $order_id, $item['barcode'], $item['name'], $price, $qty);
            $stmt->execute();
            $stmt->close();
            
            // إضافة إلى sale_items أيضاً
            $sale_item_stmt = $conn->prepare("
                INSERT INTO sale_items (sale_id, barcode, name, quantity, price, sale_price)
                VALUES (?, ?, ?, ?, ?, ?)
            ");
            $sale_item_stmt->bind_param("issidd", $new_sales_id, $item['barcode'], $item['name'], $qty, $price, $price);
            $sale_item_stmt->execute();
            $sale_item_stmt->close();
        }

        // تحديث بيانات الطلب
        $stmt = $conn->prepare("UPDATE delivery_orders SET delivery_area = ?, total_price = ?, status = 'pending' WHERE id = ?");
        $stmt->bind_param("sds", $area, $total, $order_id);
        $stmt->execute();
        $stmt->close();
        
        // إضافة سجل مبيعة جديد للطلب المحدث
        $date = date('Y-m-d H:i:s');
        $sales_stmt = $conn->prepare("
            INSERT INTO sales (id, total_price, quantity, type, date, delivery_area, delivery_fee, notes, delivery_order_id)
            VALUES (?, ?, ?, 'delivery', ?, ?, 0, ?, ?)
        ");
        $notes = "Updated Delivery Order: " . $order_id;
        $sales_stmt->bind_param("idissss", $new_sales_id, $total, $total_quantity, $date, $area, $notes, $order_id);
        $sales_stmt->execute();
        $sales_stmt->close();

        $conn->commit();
        $_SESSION['success_message'] = "تم تعديل الطلب بنجاح";
        header('Location: delivery.php');
    } catch (Exception $e) {
        $conn->rollback();
        header('Location: delivery.php?error=' . urlencode($e->getMessage()));
    }
    exit;
}

// 🗑️ حذف الطلب
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $_POST['action'] === 'delete_order') {
    $order_id = $_POST['order_id'];

    $conn->begin_transaction();
    try {
        // استرجاع الكمية للمخزون
        $res = $conn->query("SELECT barcode, quantity FROM delivery_items WHERE order_id = '$order_id'");
        while ($row = $res->fetch_assoc()) {
            $conn->query("UPDATE items SET quantity = quantity + {$row['quantity']} WHERE barcode = '{$row['barcode']}'");
        }

        // حذف المنتجات من delivery_items
        $conn->query("DELETE FROM delivery_items WHERE order_id = '$order_id'");

        // حذف سجلات المبيعات المرتبطة (sales + sale_items)
        // الربط عبر notes أو عمود delivery_order_id (إذا أضفناه)
        $sales_to_delete = $conn->query("SELECT id FROM sales WHERE type = 'delivery' AND (notes LIKE '%$order_id%' OR delivery_order_id = '$order_id')");
        while ($sale_row = $sales_to_delete->fetch_assoc()) {
            $conn->query("DELETE FROM sale_items WHERE sale_id = {$sale_row['id']}");
            $conn->query("DELETE FROM sales WHERE id = {$sale_row['id']}");
        }

        // حذف الطلب نفسه
        $conn->query("DELETE FROM delivery_orders WHERE id = '$order_id'");

        $conn->commit();
        header('Location: delivery.php?success=deleted');
    } catch (Exception $e) {
        $conn->rollback();
        header('Location: delivery.php?error=' . urlencode($e->getMessage()));
    }
    exit;
}
?>

<!DOCTYPE html>
<html dir="rtl" lang="ar">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>طلبات التوصيل</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link rel="stylesheet" href="../assets/css/delivery.css">



</head>
<body>
    <div class="container-fluid mt-4 px-4">
        <div class="d-flex justify-content-between align-items-center mb-4">
            <div class="d-flex align-items-center gap-3">
                <a href="../index.php" class="btn btn-outline-primary">
                    <i class="fas fa-home me-2"></i>
                    الرئيسية
                </a>
                <h1 class="h3 mb-0"><i class="fas fa-truck me-2"></i>إدارة طلبات التوصيل</h1>
            </div>
        </div>
        
        <div class="row">
            <div class="col-md-8">
                <!-- جدول المنتجات -->
                <div class="card">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <h5 class="card-title mb-0"><i class="fas fa-box me-2"></i>المنتجات المتوفرة</h5>
        <div class="input-group" style="width: 300px;">
            <span class="input-group-text"><i class="fas fa-search"></i></span>
            <input type="text" class="form-control" id="productSearch" placeholder="بحث عن منتج..." onkeyup="searchProducts()">
        </div>
    <script>
    function searchProducts() {
        const searchValue = document.getElementById('productSearch').value.trim().toLowerCase();
        const table = document.querySelector('.table.table-striped tbody');
        if (!table) return;
        Array.from(table.rows).forEach(row => {
            // البحث في الباركود واسم المنتج
            const barcode = row.cells[0].textContent.trim().toLowerCase();
            const name = row.cells[1].textContent.trim().toLowerCase();
            if (barcode.includes(searchValue) || name.includes(searchValue)) {
                row.style.display = '';
            } else {
                row.style.display = 'none';
            }
        });
    }
    </script>
                    </div>
                    <div class="card-body">
                        <div class="table-responsive">
                            <table class="table table-striped">
                                <thead>
                                    <tr>
                                        <th>الباركود</th>
                                        <th>اسم المنتج</th>
                                        <th>الكمية المتوفرة</th>
                                        <th>سعر البيع</th>
                                        <th>إجراءات</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php
                                    // تأكد من وجود الاتصال
                                    if (!isset($conn) || !$conn) {
                                        require_once '../includes/db.php';
                                        $conn = dbConnect();
                                    }
                                    $result = $conn->query("SELECT * FROM items");
                                    while ($item = $result->fetch_assoc()):
                                        if ($item['quantity'] > 0):
                                    ?>
                                    <tr>
                                        <td><?php echo htmlspecialchars($item['barcode']); ?></td>
                                        <td><?php echo htmlspecialchars($item['name']); ?></td>
                                        <td><?php echo htmlspecialchars($item['quantity']); ?></td>
                                        <td><?php echo htmlspecialchars($item['retail_price']); ?></td>
                                        <td>
                                            <button type="button" class="btn btn-outline-primary btn-sm" onclick="selectItem('<?php echo htmlspecialchars($item['barcode']); ?>', '<?php echo htmlspecialchars($item['name']); ?>', <?php echo $item['retail_price']; ?>)">
                                                <i class="fas fa-shopping-cart me-1"></i> اختيار
                                            </button>
                                        </td>
                                    </tr>
                                    <?php
                                        endif;
                                    endwhile;
                                    ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
                
                <!-- طلبات التوصيل الحالية -->
                <div class="card mt-4">
                    <div class="card-header bg-primary text-white">
                        <h5 class="card-title mb-0"><i class="fas fa-list me-2"></i>طلبات التوصيل الحالية</h5>
                    </div>
                    <div class="card-body">
                        <div class="table-responsive">
                            <table class="table table-striped table-hover">
                                <thead>
                                    <tr>
                                        <th>رقم الطلب</th>
                                        <th>المنتجات</th>
                                        <th>المجموع</th>
                                        <th>الإجراءات</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php
                                    // جلب الطلبات من قاعدة البيانات
                                    $orders = $conn->query("SELECT * FROM delivery_orders WHERE status = 'pending' ORDER BY date DESC");
                                    while ($order = $orders->fetch_assoc()):
                                        $order_id = $order['id'];
                                        $itemsList = [];
                                        $totalQuantity = 0;
                                        $itemsRes = $conn->query("SELECT name, quantity FROM delivery_items WHERE order_id = '$order_id'");
                                        while ($orderItem = $itemsRes->fetch_assoc()) {
                                            $itemsList[] = $orderItem['name'] . ' (' . $orderItem['quantity'] . ')';
                                            $totalQuantity += $orderItem['quantity'];
                                        }
                                    ?>
                                    <tr>
                                        <td><?php echo htmlspecialchars(substr($order['id'], 0, 8)); ?></td>
                                        <td>
                                            <span class="badge bg-secondary" title="<?php echo htmlspecialchars(implode("\n", $itemsList)); ?>">
                                                <?php echo $totalQuantity; ?> منتجات
                                            </span>
                                        </td>
                                        <td><?php echo number_format($order['total_price']); ?> د.ع</td>
                                        <td>
                                            <div class="btn-group btn-group-sm">
                                                <button type="button" class="btn btn-info" onclick="viewOrder('<?php echo htmlspecialchars($order['id']); ?>')">
                                                    <i class="fas fa-eye"></i>
                                                </button>
                                                <button type="button" class="btn btn-warning" onclick="editOrder('<?php echo htmlspecialchars($order['id']); ?>')">
                                                    <i class="fas fa-edit"></i>
                                                </button>
                                                <button type="button" class="btn btn-danger" onclick="deleteOrder('<?php echo htmlspecialchars($order['id']); ?>')">
                                                    <i class="fas fa-trash"></i>
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                    <?php endwhile; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
            
            <div class="col-md-4">
                <!-- نموذج طلب التوصيل -->
                <div class="card mb-3">
                    <div class="card-body">
                        <div class="input-group">
                            <input type="text" id="barcodeInput" class="form-control text-start" placeholder="امسح الباركود" autofocus autocomplete="off">
                            <span class="input-group-text"><i class="fas fa-barcode"></i></span>
                        </div>
                    </div>
                </div>

                <div class="card">
                    <div class="card-header bg-success text-white d-flex justify-content-between align-items-center">
                        <h5 class="card-title mb-0"><i class="fas fa-truck me-2"></i>طلب توصيل</h5>
                        <span class="badge bg-light text-dark fs-6">المجموع: <span id="totalAmount">0</span> د.ع</span>
                    </div>
                    <div class="card-body">
                        <form method="POST" id="deliveryForm">
                            <input type="hidden" name="action" value="create_delivery">
                            <input type="hidden" name="itemsData" id="itemsData" value="[]">
                            
                            <div class="table-responsive mb-3">
                                <table class="table table-sm" id="selectedItemsTable">
                                    <thead>
                                        <tr>
                                            <th>المنتج</th>
                                            <th>السعر</th>
                                            <th>الكمية</th>
                                            <th>المجموع</th>
                                            <th></th>
                                        </tr>
                                    </thead>
                                    <tbody></tbody>
                                </table>
                            </div>
                            
                            <input type="hidden" name="delivery_area" id="deliveryArea" value="baghdad">
                            <button type="button" class="btn btn-success w-100" onclick="showConfirmOrder()" id="submitBtn" disabled>
                                <i class="fas fa-check-circle me-2"></i>تنفيذ الطلب
                            </button>
                        </form>
                    </div>
                </div>
            </div>
        </div>
        
        <div class="mt-3">
            <a href="../index.php" class="btn btn-outline-secondary"><i class="fas fa-arrow-right me-2"></i>عودة</a>
        </div>
    </div>

    <!-- نافذة معاينة الطلب -->
    <div class="modal fade" id="orderPreviewModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header bg-info text-white">
                    <h5 class="modal-title"><i class="fas fa-info-circle me-2"></i>تفاصيل الطلب</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <h6 class="fw-bold">المنتجات:</h6>
                        <div id="orderItemsList" class="list-group list-group-flush"></div>
                    </div>
                    <hr>
                    <div class="text-end">
                        <h5 class="fw-bold">المجموع: <span id="orderTotal" class="text-primary"></span></h5>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إغلاق</button>
                </div>
            </div>
        </div>
    </div>

    <!-- نافذة تعديل الطلب -->
    <div class="modal fade" id="editOrderModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header bg-warning text-dark">
                    <h5 class="modal-title"><i class="fas fa-edit me-2"></i>تعديل الطلب</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <form id="editOrderForm" method="POST">
                        <input type="hidden" name="action" value="update_order">
                        <input type="hidden" name="order_id" id="editOrderId">
                        <input type="hidden" name="delivery_fee" id="editDeliveryFeeInput">



                        <div class="table-responsive mb-3">
                            <table class="table table-bordered">
                                <thead class="table-light">
                                    <tr>
                                        <th>المنتج</th>
                                        <th>السعر</th>
                                        <th>الكمية</th>
                                        <th>المجموع</th>
                                        <th></th>
                                    </tr>
                                </thead>
                                <tbody id="editItemsList"></tbody>
                                <tfoot>

                                    <tr>
                                        <td colspan="3" class="text-end"><strong>المجموع الكلي:</strong></td>
                                        <td colspan="2" class="fw-bold text-primary" id="editTotalPrice"></td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                        
                        <div class="row mb-3">
                            <input type="hidden" name="edit_delivery_area" value="baghdad">
                        </div>
                    </form>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إلغاء</button>
                    <button type="submit" form="editOrderForm" class="btn btn-warning">
                        <i class="fas fa-save me-2"></i>حفظ التعديلات
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- نافذة تأكيد الحذف -->
    <div class="modal fade" id="deleteConfirmModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header bg-danger text-white">
                    <h5 class="modal-title"><i class="fas fa-exclamation-triangle me-2"></i>تأكيد الحذف</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="text-center mb-3">
                        <i class="fas fa-trash-alt text-danger fa-3x mb-3"></i>
                        <h5>هل أنت متأكد من حذف هذا الطلب؟</h5>
                        <p class="text-muted">سيتم حذف الطلب وإرجاع الكميات إلى المخزون.</p>
                    </div>
                    <div class="alert alert-warning" role="alert">
                        <i class="fas fa-info-circle me-2"></i>
                        هذا الإجراء لا يمكن التراجع عنه.
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
                        <i class="fas fa-times me-2"></i>إلغاء
                    </button>
                    <button type="button" class="btn btn-danger" id="confirmDeleteBtn">
                        <i class="fas fa-trash-alt me-2"></i>حذف الطلب
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- نافذة رسالة النجاح -->
    <div class="modal fade" id="successModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-sm modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header bg-success text-white">
                    <h5 class="modal-title"><i class="fas fa-check-circle me-2"></i>نجاح</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body text-center">
                    <p class="mb-0">تم حفظ التعديلات بنجاح</p>
                </div>
                <div class="modal-footer justify-content-center">
                    <button type="button" class="btn btn-success" data-bs-dismiss="modal">حسناً</button>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        // جلب المنتجات من قاعدة البيانات إلى جافاسكريبت (مرة واحدة فقط)
        const items = <?php
            $result = $conn->query("SELECT * FROM items");
            $jsItems = [];
            while ($row = $result->fetch_assoc()) {
                $jsItems[] = $row;
            }
            echo json_encode($jsItems, JSON_UNESCAPED_UNICODE);
        ?>;

        let selectedItems = [];
        let total = 0;
        let barcodeBuffer = '';
        let barcodeTimeout;
        let inactivityTimeout;

        // تعريف الدوال الأساسية في الأعلى
        window.findItemByBarcode = function(barcode) {
            return items.find(item => item.barcode === barcode && item.quantity > 0);
        }

        window.selectItem = function(barcode, name, price) {
            const product = items.find(item => item.barcode === barcode);
            if (!product) return;
            const retail_price = parseFloat(product.retail_price);
            const retail_price_two = product.retail_price_two ? parseFloat(product.retail_price_two) : 0;
            // البحث عن المنتج في القائمة
            const existingItem = selectedItems.find(item => item.barcode === barcode);
            if (existingItem) {
                existingItem.quantity++;
                existingItem.price = calculateTotalPrice(retail_price, retail_price_two, existingItem.quantity) / existingItem.quantity;
            } else {
                selectedItems.push({
                    barcode: barcode,
                    name: name,
                    price: retail_price,
                    retail_price: retail_price,
                    retail_price_two: retail_price_two,
                    quantity: 1
                });
            }
            document.getElementById('submitBtn').disabled = false;
            updateDisplay();
        }

        // باقي الدوال كما هي ...

        // إخفاء التنبيهات تلقائياً بعد 3 ثواني
        document.addEventListener('DOMContentLoaded', function() {
            // عرض رسالة النجاح إذا وجدت
            <?php if (isset($_SESSION['success_message'])): ?>
                new bootstrap.Modal(document.getElementById('successModal')).show();
                <?php unset($_SESSION['success_message']); ?>
            <?php endif; ?>
            const alerts = document.querySelectorAll('.alert');
            alerts.forEach(alert => {
                setTimeout(() => {
                    const closeBtn = alert.querySelector('.btn-close');
                    if (closeBtn) closeBtn.click();
                }, 3000);
            });
        });

        // معالجة الباركود بشكل آمن بعد تحميل الصفحة
        document.addEventListener('DOMContentLoaded', function() {
            var barcodeInput = document.getElementById('barcodeInput');
            if (barcodeInput) {
                barcodeInput.addEventListener('keypress', function(e) {
                    if (e.key === 'Enter') {
                        e.preventDefault();
                        const barcode = this.value.trim();
                        if (barcode) {
                            const item = findItemByBarcode(barcode);
                            if (item) {
                                selectItem(item.barcode, item.name, item.retail_price);
                                this.value = '';
                            } else {
                                alert('المنتج غير موجود أو نفد من المخزون');
                            }
                        }
                    }
                });
            }
        });

        // ... باقي الدوال كما هي ...

        function removeItem(index) {
            selectedItems.splice(index, 1);
            // تعطيل زر تنفيذ الطلب إذا لم تعد هناك منتجات
            document.getElementById('submitBtn').disabled = selectedItems.length === 0;
            updateDisplay();
        }

        function updateQuantity(index, newQuantity) {
            if (newQuantity > 0) {
                const item = selectedItems[index];
                item.quantity = parseInt(newQuantity);
                const totalPrice = calculateTotalPrice(item.retail_price, item.retail_price_two, item.quantity);
                item.price = totalPrice / item.quantity;
                updateDisplay();
            }
        }



        function calculateTotalPrice(retail_price, retail_price_two, quantity) {
            // التحقق من وجود سعر للقطعتين
            if (!retail_price_two || retail_price_two === 0 || isNaN(retail_price_two)) {
                // إذا لم يكن هناك سعر للقطعتين، اضرب سعر القطعة بالكمية
                return retail_price * quantity;
            } else {
                // إذا كان هناك سعر للقطعتين، استخدم الحساب بالأزواج
                const pairs = Math.floor(quantity / 2); // عدد الأزواج الكاملة
                const singles = quantity % 2; // القطع المفردة المتبقية
                return (pairs * retail_price_two) + (singles * retail_price);
            }
        }

        function updateDisplay() {
            const tbody = document.querySelector('#selectedItemsTable tbody');
            tbody.innerHTML = '';
            total = 0;

            selectedItems.forEach((item, index) => {
                const totalPrice = calculateTotalPrice(item.retail_price, item.retail_price_two, item.quantity);
                const pricePerUnit = totalPrice / item.quantity;
                total += totalPrice;

                const tr = document.createElement('tr');
                tr.innerHTML = `
                    <td>${item.name}</td>
                    <td>${number_format(pricePerUnit)} د.ع</td>
                    <td>
                        <input type="number" class="form-control form-control-sm quantity-input" value="${item.quantity}" 
                               min="1" onchange="updateQuantity(${index}, this.value)">
                    </td>
                    <td>${number_format(totalPrice)} د.ع</td>
                    <td>
                        <button type="button" class="btn btn-danger btn-sm" onclick="removeItem(${index})">
                            <i class="fas fa-times"></i>
                        </button>
                    </td>
                `;
                tbody.appendChild(tr);
            });

            // تحديث المجموع
            document.getElementById('totalAmount').textContent = number_format(total);
            document.getElementById('itemsData').value = JSON.stringify({
                items: selectedItems,
                deliveryFee: 0,
                total: total
            });

            // تحديث حالة زر تنفيذ الطلب
            document.getElementById('submitBtn').disabled = selectedItems.length === 0;
        }

        function number_format(number) {
            return number.toLocaleString('en-US', { minimumFractionDigits: 0, maximumFractionDigits: 0 });
        }

        function updateEditItemQuantity(index, newQuantity, retail_price, retail_price_two) {
            if (newQuantity > 0) {
                const row = document.querySelector(`#editItemsList tr:nth-child(${index + 1})`);
                const totalPrice = calculateTotalPrice(retail_price, retail_price_two, parseInt(newQuantity));
                const pricePerUnit = totalPrice / newQuantity;
                
                // تحديث سعر الوحدة
                row.cells[1].textContent = number_format(pricePerUnit) + ' د.ع';
                // تحديث السعر الإجمالي
                row.cells[3].textContent = number_format(totalPrice) + ' د.ع';
                // تحديث السعر المخفي
                row.querySelector('input[name$="[price]"]').value = pricePerUnit;
                
                // تحديث المجموع الكلي
                updateEditTotal();
            }
        }
        
        function updateEditTotal() {
            let total = 0;
            const rows = document.querySelectorAll('#editItemsList tr');
            
            rows.forEach((row, index) => {
                const price = parseFloat(row.querySelector(`input[name="items[${index}][price]"]`).value);
                const quantity = parseInt(row.querySelector(`input[name="quantities[${index}]"]`).value);
                total += price * quantity;
            });
            
            document.getElementById('editTotalPrice').textContent = number_format(total) + ' د.ع';
        }



        function showConfirmOrder() {
            if (selectedItems.length === 0) {
                alert('الرجاء اختيار منتج واحد على الأقل');
                return;
            }
            document.querySelector('#deliveryForm').submit();
        }

        // عرض تفاصيل الطلب
        function viewOrder(orderId) {
            // جلب الطلبات من قاعدة البيانات (تمريرها من PHP)
            const sales = <?php
                $ordersArr = [];
                $orders = $conn->query("SELECT * FROM delivery_orders WHERE status = 'pending' ORDER BY date DESC");
                while ($order = $orders->fetch_assoc()) {
                    $order_id = $order['id'];
                    $orderItems = [];
                    $itemsRes = $conn->query("SELECT barcode, name, price, quantity FROM delivery_items WHERE order_id = '$order_id'");
                    while ($orderItem = $itemsRes->fetch_assoc()) {
                        $orderItems[] = $orderItem;
                    }
                    $ordersArr[] = [
                        'id' => $order['id'],
                        'delivery_area' => $order['delivery_area'],
                        'delivery_fee' => $order['delivery_fee'],
                        'total_price' => $order['total_price'],
                        'date' => $order['date'],
                        'status' => $order['status'],
                        'items' => $orderItems
                    ];
                }
                echo json_encode($ordersArr, JSON_UNESCAPED_UNICODE);
            ?>;
            const order = sales.find(sale => sale.id === orderId);
            
            if (order) {
                // تحديث محتوى النافذة المنبثقة
                const itemsList = document.getElementById('orderItemsList');
                itemsList.innerHTML = '';
                
                // إضافة المنتجات
                order.items.forEach(item => {
                    const itemTotal = item.quantity * item.price;
                    const listItem = document.createElement('div');
                    listItem.className = 'list-group-item d-flex justify-content-between align-items-center';
                    listItem.innerHTML = `
                        <div>
                            <h6 class="mb-0">${item.name}</h6>
                            <small class="text-muted">${item.quantity} x ${number_format(item.price)} د.ع</small>
                        </div>
                        <span class="badge bg-primary rounded-pill">${number_format(itemTotal)} د.ع</span>
                    `;
                    itemsList.appendChild(listItem);
                });
                
                // تحديث المجموع
                document.getElementById('orderTotal').textContent = 
                    number_format(order.total_price) + ' د.ع';
                
                // عرض النافذة المنبثقة
                new bootstrap.Modal(document.getElementById('orderPreviewModal')).show();
            }
        }



        // تهيئة مستمعي الأحداث لمنطقة التوصيل
        document.addEventListener('DOMContentLoaded', function() {
            document.querySelectorAll('input[name="edit_delivery_area"]').forEach(radio => {
                radio.addEventListener('change', updateEditTotal);
            });
        });

        // تعديل الطلب
        function editOrder(orderId) {
            // جلب الطلبات والمنتجات من قاعدة البيانات (تمريرها من PHP)
            const sales = <?php
                $ordersArr = [];
                $orders = $conn->query("SELECT * FROM delivery_orders WHERE status = 'pending' ORDER BY date DESC");
                while ($order = $orders->fetch_assoc()) {
                    $order_id = $order['id'];
                    $orderItems = [];
                    $itemsRes = $conn->query("SELECT barcode, name, price, quantity FROM delivery_items WHERE order_id = '$order_id'");
                    while ($orderItem = $itemsRes->fetch_assoc()) {
                        $orderItems[] = $orderItem;
                    }
                    $ordersArr[] = [
                        'id' => $order['id'],
                        'delivery_area' => $order['delivery_area'],
                        'delivery_fee' => $order['delivery_fee'],
                        'total_price' => $order['total_price'],
                        'date' => $order['date'],
                        'status' => $order['status'],
                        'items' => $orderItems
                    ];
                }
                echo json_encode($ordersArr, JSON_UNESCAPED_UNICODE);
            ?>;
            const items = <?php
                $itemsArr = [];
                $result = $conn->query("SELECT * FROM items");
                while ($row = $result->fetch_assoc()) {
                    $itemsArr[] = $row;
                }
                echo json_encode($itemsArr, JSON_UNESCAPED_UNICODE);
            ?>;
            const order = sales.find(sale => sale.id === orderId);
            
            if (order) {
                document.getElementById('editOrderId').value = orderId;
                const tbody = document.getElementById('editItemsList');
                tbody.innerHTML = '';
                let total = 0;
                order.items.forEach((item, index) => {
                    const currentProduct = items.find(p => p.barcode === item.barcode);
                    const retail_price = parseFloat(currentProduct ? currentProduct.retail_price : item.price);
                    const retail_price_two = currentProduct && currentProduct.retail_price_two ? parseFloat(currentProduct.retail_price_two) : 0;
                    const totalPrice = calculateTotalPrice(retail_price, retail_price_two, item.quantity);
                    const pricePerUnit = totalPrice / item.quantity;
                    total += totalPrice;
                    const tr = document.createElement('tr');
                    tr.innerHTML = `
                        <td>${item.name}</td>
                        <td>${number_format(pricePerUnit)} د.ع</td>
                        <td>
                            <input type="number" class="form-control form-control-sm" 
                                   name="quantities[${index}]" value="${item.quantity}" min="1"
                                   onchange="updateEditItemQuantity(${index}, this.value, ${retail_price}, ${retail_price_two})">
                            <input type="hidden" name="items[${index}][barcode]" value="${item.barcode}">
                            <input type="hidden" name="items[${index}][name]" value="${item.name}">
                            <input type="hidden" name="items[${index}][retail_price]" value="${retail_price}">
                            <input type="hidden" name="items[${index}][retail_price_two]" value="${retail_price_two}">
                            <input type="hidden" name="items[${index}][price]" value="${pricePerUnit}">
                        </td>
                        <td>${number_format(totalPrice)} د.ع</td>
                        <td>
                            <button type="button" class="btn btn-danger btn-sm" onclick="removeEditItem(this)">
                                <i class="fas fa-times"></i>
                            </button>
                        </td>
                    `;
                    tbody.appendChild(tr);
                });
                document.getElementById('editTotalPrice').textContent = number_format(total) + ' د.ع';
                // إضافة حقل الباركود وزر الإضافة إذا لم يكونا موجودين
                if (!document.getElementById('editBarcodeInput')) {
                    const barcodeDiv = document.createElement('div');
                    barcodeDiv.className = 'input-group mb-3';
                    barcodeDiv.innerHTML = `
                        <input type="text" id="editBarcodeInput" class="form-control" placeholder="امسح أو أدخل باركود المنتج">
                        <button type="button" class="btn btn-primary" id="addProductBtn">
                            <i class="fas fa-plus"></i> إضافة
                        </button>
                    `;
                    tbody.parentElement.parentElement.insertBefore(barcodeDiv, tbody.parentElement);
                    
                    // إضافة مستمعي الأحداث فوراً بعد إنشاء العناصر
                    const editBarcodeInput = document.getElementById('editBarcodeInput');
                    const addProductBtn = document.getElementById('addProductBtn');
                    
                    if (editBarcodeInput) {
                        editBarcodeInput.addEventListener('keypress', function(e) {
                            if (e.key === 'Enter') {
                                e.preventDefault();
                                addProductByBarcode();
                            }
                        });
                        // تركيز على حقل الباركود
                        editBarcodeInput.focus();
                    }
                    
                    if (addProductBtn) {
                        addProductBtn.addEventListener('click', function(e) {
                            e.preventDefault();
                            addProductByBarcode();
                        });
                    }
                }
                const modal = new bootstrap.Modal(document.getElementById('editOrderModal'));
                modal.show();
            }
        }
        

        
        // إضافة منتج جديد باستخدام الباركود
        function addProductByBarcode() {
            const barcodeInput = document.getElementById('editBarcodeInput');
            if (!barcodeInput) return;
            
            const barcode = barcodeInput.value.trim();
            if (!barcode) return;

            const product = items.find(item => item.barcode === barcode);

            if (!product) {
                alert('لم يتم العثور على المنتج');
                return;
            }

            if (product.quantity <= 0) {
                alert('المنتج غير متوفر في المخزون');
                return;
            }

            // إضافة صف جديد للجدول
            const tbody = document.getElementById('editItemsList');
            const itemIndex = tbody.querySelectorAll('tr').length;
            const retail_price = parseFloat(product.retail_price);
            const retail_price_two = product.retail_price_two ? parseFloat(product.retail_price_two) : 0;
            
            const tr = document.createElement('tr');
            tr.innerHTML = `
                <td>${product.name}</td>
                <td>${number_format(retail_price)} د.ع</td>
                <td>
                    <input type="number" class="form-control form-control-sm" 
                           name="quantities[${itemIndex}]" value="1" min="1"
                           onchange="updateEditItemQuantity(${itemIndex}, this.value, ${retail_price}, ${retail_price_two})">
                    <input type="hidden" name="items[${itemIndex}][barcode]" value="${product.barcode}">
                    <input type="hidden" name="items[${itemIndex}][name]" value="${product.name}">
                    <input type="hidden" name="items[${itemIndex}][retail_price]" value="${retail_price}">
                    <input type="hidden" name="items[${itemIndex}][retail_price_two]" value="${retail_price_two}">
                    <input type="hidden" name="items[${itemIndex}][price]" value="${retail_price}">
                </td>
                <td>${number_format(retail_price)} د.ع</td>
                <td>
                    <button type="button" class="btn btn-danger btn-sm" onclick="removeEditItem(this)">
                        <i class="fas fa-times"></i>
                    </button>
                </td>
            `;
            tbody.appendChild(tr);

            // مسح حقل الباركود
            barcodeInput.value = '';
            
            // تحديث المجموع
            updateEditTotal();
        }

        // تهيئة مستمعي الأحداث للباركود (مع فحص وجود العناصر)
        const editBarcodeInput = document.getElementById('editBarcodeInput');
        const addProductBtn = document.getElementById('addProductBtn');
        
        if (editBarcodeInput) {
            editBarcodeInput.addEventListener('keypress', function(e) {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    addProductByBarcode();
                }
            });
        }

        if (addProductBtn) {
            addProductBtn.addEventListener('click', function(e) {
                e.preventDefault();
                addProductByBarcode();
            });
        }

        // تحديث المجموع عند تغيير الكمية
        function updateEditTotal() {
            const tbody = document.getElementById('editItemsList');
            let total = 0;
            
            tbody.querySelectorAll('tr').forEach(tr => {
                const price = parseFloat(tr.querySelector('input[name$="[price]"]').value);
                const quantity = parseInt(tr.querySelector('input[type="number"]').value);
                const subtotal = price * quantity;
                total += subtotal;
                
                tr.cells[3].textContent = number_format(subtotal) + ' د.ع';
            });
            
            // تحديث المجموع
            document.getElementById('editTotalPrice').textContent = number_format(total) + ' د.ع';
        }
        
        // حذف منتج من الطلب
        function removeEditItem(btn) {
            const tr = btn.closest('tr');
            tr.remove();
            updateEditTotal();
        }

        // حذف الطلب
        // حذف الطلب
        function deleteOrder(orderId) {
            // جلب الطلبات من قاعدة البيانات (تمريرها من PHP)
            const sales = <?php
                $ordersArr = [];
                $orders = $conn->query("SELECT * FROM delivery_orders WHERE status = 'pending' ORDER BY date DESC");
                while ($order = $orders->fetch_assoc()) {
                    $order_id = $order['id'];
                    $orderItems = [];
                    $itemsRes = $conn->query("SELECT barcode, name, price, quantity FROM delivery_items WHERE order_id = '$order_id'");
                    while ($orderItem = $itemsRes->fetch_assoc()) {
                        $orderItems[] = $orderItem;
                    }
                    $ordersArr[] = [
                        'id' => $order['id'],
                        'delivery_area' => $order['delivery_area'],
                        'delivery_fee' => $order['delivery_fee'],
                        'total_price' => $order['total_price'],
                        'date' => $order['date'],
                        'status' => $order['status'],
                        'items' => $orderItems
                    ];
                }
                echo json_encode($ordersArr, JSON_UNESCAPED_UNICODE);
            ?>;
            const order = sales.find(sale => sale.id === orderId);
            if (!order) {
                alert('لم يتم العثور على الطلب');
                return;
            }
            const modal = new bootstrap.Modal(document.getElementById('deleteConfirmModal'));
            const confirmBtn = document.getElementById('confirmDeleteBtn');
            confirmBtn.onclick = function() {
                const form = document.createElement('form');
                form.method = 'POST';
                form.action = 'delivery.php';
                const actionInput = document.createElement('input');
                actionInput.type = 'hidden';
                actionInput.name = 'action';
                actionInput.value = 'delete_order';
                form.appendChild(actionInput);
                const orderIdInput = document.createElement('input');
                orderIdInput.type = 'hidden';
                orderIdInput.name = 'order_id';
                orderIdInput.value = orderId;
                form.appendChild(orderIdInput);
                document.body.appendChild(form);
                form.submit();
            };
            modal.show();
        }
    </script>
</body>
</html>
        }
    </script>
</body>
</html>
