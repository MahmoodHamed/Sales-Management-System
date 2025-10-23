<?php
session_start();



ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once '../includes/config.php';
require_once '../includes/db.php';


$conn = dbConnect();

// تحديث أسماء المنتجات المفقودة في جدول return_items
$update_names_query = "
    UPDATE return_items r 
    JOIN items i ON r.barcode COLLATE utf8mb4_general_ci = i.barcode COLLATE utf8mb4_general_ci 
    SET r.name = i.name 
    WHERE r.name IS NULL OR r.name = ''
";
$conn->query($update_names_query);

// جلب المبيعات من قاعدة البيانات مقسمة حسب النوع
$sales = [
    'direct' => [],
    'delivery' => [],
    'wholesale' => []
];

// جلب المبيعات المباشرة مع تفاصيل المنتجات
$direct_query = "
    SELECT s.*, si.barcode, COALESCE(si.name, i.name, 'منتج غير معروف') as name, si.quantity, si.sale_price, si.retail_price, si.retail_price_two
    FROM sales s 
    LEFT JOIN sale_items si ON s.id = si.sale_id 
    LEFT JOIN items i ON si.barcode COLLATE utf8mb4_general_ci = i.barcode COLLATE utf8mb4_general_ci
    WHERE s.type = 'direct' AND s.is_return = 0 AND si.barcode IS NOT NULL
    ORDER BY s.date DESC
";
$result = $conn->query($direct_query);
while ($row = $result->fetch_assoc()) {
    $sales['direct'][] = $row;
}

// جلب مبيعات التوصيل - نحتاج لربطها بشكل صحيح
$delivery_query = "
    SELECT s.id, s.date, s.total_price, s.type, si.barcode, COALESCE(si.name, i.name, 'منتج غير معروف') as name, si.quantity, si.price as sale_price
    FROM sales s 
    LEFT JOIN sale_items si ON s.id = si.sale_id 
    LEFT JOIN items i ON si.barcode COLLATE utf8mb4_general_ci = i.barcode COLLATE utf8mb4_general_ci
    WHERE s.type = 'delivery' AND s.is_return = 0 AND si.barcode IS NOT NULL
    ORDER BY s.date DESC
";
$result = $conn->query($delivery_query);
while ($row = $result->fetch_assoc()) {
    $sales['delivery'][] = $row;
}

// جلب مبيعات الجملة مع تفاصيل المنتجات
$wholesale_query = "
    SELECT s.*, si.barcode, COALESCE(si.name, i.name, 'منتج غير معروف') as name, si.quantity, si.sale_price, si.retail_price, si.retail_price_two
    FROM sales s 
    LEFT JOIN sale_items si ON s.id = si.sale_id 
    LEFT JOIN items i ON si.barcode COLLATE utf8mb4_general_ci = i.barcode COLLATE utf8mb4_general_ci
    WHERE s.type = 'wholesale' AND s.is_return = 0 AND si.barcode IS NOT NULL
    ORDER BY s.date DESC
";
$result = $conn->query($wholesale_query);
while ($row = $result->fetch_assoc()) {
    $sales['wholesale'][] = $row;
}

// جلب كل الرواجع مع العناصر الخاصة بها
$returns = ['returns' => []];
$result = $conn->query("SELECT * FROM returns ORDER BY date DESC");
while ($row = $result->fetch_assoc()) {
    $return_id = $row['id'];
    // جلب العناصر المرتجعة لهذا الراجع مع أسماء المنتجات الصحيحة
    $items_stmt = $conn->prepare("
        SELECT 
            r.barcode, 
            r.quantity, 
            r.sale_price as price,
            COALESCE(r.name, i.name, 'منتج غير معروف') as name,
            i.retail_price, 
            i.wholesale_price 
        FROM return_items r 
        LEFT JOIN items i ON r.barcode COLLATE utf8mb4_general_ci = i.barcode COLLATE utf8mb4_general_ci 
        WHERE r.return_id = ?
    ");
    $items_stmt->bind_param("s", $return_id);
    $items_stmt->execute();
    $items_result = $items_stmt->get_result();
    $return_items = [];
    while ($item = $items_result->fetch_assoc()) {
        $return_items[] = [
            'barcode' => $item['barcode'],
            'name' => $item['name'],
            'quantity' => (int)$item['quantity'],
            'price' => (float)$item['price'],
            'retail_price' => (float)$item['retail_price'],
            'wholesale_price' => (float)$item['wholesale_price'],
        ];
    }
    $items_stmt->close();
    $returns['returns'][] = [
        'id' => $row['id'],
        'date' => $row['date'],
        'total' => (float)$row['total_amount'],
        'items' => $return_items,
        'notes' => $row['notes'],
    ];
}
// ...existing code...

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'returns') {
    header('Location: ../index.php');
    exit;
}

date_default_timezone_set('Asia/Baghdad');

// ⛔ إلغاء المرتجع
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $_POST['action'] === 'delete_return') {
    $returnId = $_POST['return_id'];

    $conn->begin_transaction();
    try {
        // جلب المنتجات المرتجعة
        $stmt = $conn->prepare("SELECT barcode, quantity FROM return_items WHERE return_id = ?");
        $stmt->bind_param("s", $returnId);
        $stmt->execute();
        $result = $stmt->get_result();

        while ($row = $result->fetch_assoc()) {
            $barcode = $row['barcode'];
            $quantity = $row['quantity'];
            
            // 1. إنقاص الكمية من المخزون (عكس الإرجاع)
            $update = $conn->prepare("UPDATE items SET quantity = quantity - ? WHERE barcode = ?");
            $update->bind_param("is", $quantity, $barcode);
            $update->execute();

            // 2. إرجاع الكمية إلى المبيعات الأصلية
            // البحث في المبيعات المباشرة أولاً
            $stmt2 = $conn->prepare("
                UPDATE sale_items 
                SET quantity = quantity + ? 
                WHERE barcode = ? 
                ORDER BY sale_id DESC 
                LIMIT 1
            ");
            $stmt2->bind_param("is", $quantity, $barcode);
            $stmt2->execute();
            $affected_direct = $stmt2->affected_rows;
            $stmt2->close();

            // إذا لم يتم العثور على المنتج في المبيعات المباشرة، ابحث في التوصيل
            if ($affected_direct == 0) {
                $stmt2 = $conn->prepare("
                    UPDATE delivery_items 
                    SET quantity = quantity + ? 
                    WHERE barcode = ? 
                    ORDER BY order_id DESC 
                    LIMIT 1
                ");
                $stmt2->bind_param("is", $quantity, $barcode);
                $stmt2->execute();
                $affected_delivery = $stmt2->affected_rows;
                $stmt2->close();

                // إذا لم يتم العثور على المنتج في التوصيل، ابحث في الجملة
                if ($affected_delivery == 0) {
                    $stmt2 = $conn->prepare("
                        UPDATE sale_items si
                        JOIN sales s ON si.sale_id = s.id
                        SET si.quantity = si.quantity + ? 
                        WHERE si.barcode = ? AND s.type = 'wholesale'
                        ORDER BY s.date DESC 
                        LIMIT 1
                    ");
                    $stmt2->bind_param("is", $quantity, $barcode);
                    $stmt2->execute();
                    $stmt2->close();
                }
            }
        }
        $stmt->close();

        // حذف سجلات الإرجاع
        $conn->query("DELETE FROM return_items WHERE return_id = '$returnId'");
        $conn->query("DELETE FROM returns WHERE id = '$returnId'");
        
        $conn->commit();
        echo json_encode(['success' => true, 'message' => 'تم حذف الراجع وإرجاع المبيعات والمخزون بنجاح']);
    } catch (Exception $e) {
        $conn->rollback();
        echo json_encode(['success' => false, 'message' => 'حدث خطأ أثناء الحذف: ' . $e->getMessage()]);
    }
    exit;
}

// ✅ إضافة مرتجع جديد
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $_POST['action'] === 'add_return') {
    $returnData = json_decode($_POST['itemsData'], true);
    if (empty($returnData['items'])) {
        header('Location: returns.php?error=no_items');
        exit;
    }

    $conn->begin_transaction();
    try {
        $return_id = uniqid('ret_');
        $total_items_count = 0;
        $total_returned_amount = 0;
        $total_wholesale_cost = 0;

        foreach ($returnData['items'] as &$returnItem) {
            // تحقق من عدم إرجاع كمية أكبر من المباعة
            $available_qty = 0;
            if (in_array($source_type, ['direct', 'wholesale'])) {
                $qty_stmt = $conn->prepare("SELECT SUM(quantity) FROM sale_items WHERE sale_id = ? AND barcode = ?");
                $qty_stmt->bind_param("is", $source_id, $barcode);
                $qty_stmt->execute();
                $qty_stmt->bind_result($available_qty);
                $qty_stmt->fetch();
                $qty_stmt->close();
            } elseif ($source_type === 'delivery') {
                $qty_stmt = $conn->prepare("SELECT SUM(quantity) FROM delivery_items WHERE order_id = ? AND barcode = ?");
                $qty_stmt->bind_param("is", $source_id, $barcode);
                $qty_stmt->execute();
                $qty_stmt->bind_result($available_qty);
                $qty_stmt->fetch();
                $qty_stmt->close();
            }
            if ($quantity > $available_qty) {
                echo '<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>';
                echo '<script>Swal.fire({
                    icon: "error",
                    title: "تنبيه!",
                    html: "لا يمكن إرجاع كمية أكبر من الكمية المباعة للمنتج:<br><b>' . htmlspecialchars($barcode) . '</b><br>المباع: <b>' . $available_qty . '</b>، المطلوب إرجاعه: <b>' . $quantity . '</b>",
                    confirmButtonText: "موافق"
                }).then(() => { window.history.back(); });</script>';
                exit;
            }
            $barcode = $returnItem['barcode'];
            $quantity = (int)$returnItem['quantity'];
            $source_type = isset($returnItem['source_type']) ? $returnItem['source_type'] : '';
            $source_id = isset($returnItem['source_id']) ? $returnItem['source_id'] : '';
            if ($quantity <= 0) {
                throw new Exception('الكمية يجب أن تكون أكبر من صفر.');
            }
            // جلب أسعار البيع والجملة واسم المنتج
            $stmt = $conn->prepare("SELECT name, retail_price, wholesale_price FROM items WHERE barcode = ?");
            $stmt->bind_param("s", $barcode);
            $stmt->execute();
            $stmt->bind_result($product_name, $sale_price, $wholesale_price);
            $found = $stmt->fetch();
            $stmt->close();
            if (!$found) {
                throw new Exception('المنتج غير موجود في قاعدة البيانات: ' . htmlspecialchars($barcode));
            }
            $returnItem['sale_price'] = isset($returnItem['price']) && $returnItem['price'] > 0 ? (float)$returnItem['price'] : (float)$sale_price;
            $returnItem['name'] = $product_name;
            $total_items_count += $quantity;
            $total_returned_amount += $returnItem['sale_price'] * $quantity;
            $total_wholesale_cost += $wholesale_price * $quantity;
            // 1. تحديث الكمية في المخزون (زيادة)
            $update = $conn->prepare("UPDATE items SET quantity = quantity + ? WHERE barcode = ?");
            $update->bind_param("is", $quantity, $barcode);
            $update->execute();
            $update->close();
            // 2. خصم الكمية من المصدر الصحيح فقط وحذف السجلات الفارغة
            if (in_array($source_type, ['direct', 'delivery', 'wholesale']) && !empty($source_id)) {
                $stmt = $conn->prepare("SELECT id, quantity FROM sale_items WHERE sale_id = ? AND barcode = ? AND quantity > 0 ORDER BY id ASC");
                $stmt->bind_param("is", $source_id, $barcode);
                $stmt->execute();
                $result = $stmt->get_result();
                $qty_to_deduct = $quantity;
                while ($row = $result->fetch_assoc()) {
                    if ($qty_to_deduct <= 0) break;
                    $row_qty = (int)$row['quantity'];
                    if ($row_qty <= $qty_to_deduct) {
                        // حذف السطر بالكامل
                        $del = $conn->prepare("DELETE FROM sale_items WHERE id = ?");
                        $del->bind_param("i", $row['id']);
                        $del->execute();
                        $del->close();
                        $qty_to_deduct -= $row_qty;
                    } else {
                        // خصم جزئي
                        $new_qty = $row_qty - $qty_to_deduct;
                        $upd = $conn->prepare("UPDATE sale_items SET quantity = ? WHERE id = ?");
                        $upd->bind_param("ii", $new_qty, $row['id']);
                        $upd->execute();
                        $upd->close();
                        $qty_to_deduct = 0;
                    }
                }
                $stmt->close();
                // حذف سجل المبيعات إذا لم يتبق له عناصر
                $check = $conn->prepare("SELECT COUNT(*) FROM sale_items WHERE sale_id = ?");
                $check->bind_param("i", $source_id);
                $check->execute();
                $check->bind_result($cnt);
                $check->fetch();
                $check->close();
                if ($cnt == 0) {
                    $del_sale = $conn->prepare("DELETE FROM sales WHERE id = ?");
                    $del_sale->bind_param("i", $source_id);
                    $del_sale->execute();
                    $del_sale->close();
                } else {
                    // تحديث مجموع البيع بعد الإرجاع الجزئي
                    $sum_stmt = $conn->prepare("SELECT SUM(quantity * sale_price) FROM sale_items WHERE sale_id = ?");
                    $sum_stmt->bind_param("i", $source_id);
                    $sum_stmt->execute();
                    $sum_stmt->bind_result($new_total);
                    $sum_stmt->fetch();
                    $sum_stmt->close();
                    $update_sale = $conn->prepare("UPDATE sales SET total_price = ? WHERE id = ?");
                    $update_sale->bind_param("di", $new_total, $source_id);
                    $update_sale->execute();
                    $update_sale->close();
                }
            } else {
                // سجل خطأ مفصل للمساعدة في تتبع السبب
                $debug = json_encode($returnItem, JSON_UNESCAPED_UNICODE);
                throw new Exception('نوع مصدر الإرجاع غير معروف أو مفقود. بيانات المنتج: ' . $debug);
            }
        }

        // حفظ بيانات المرتجع
        $stmt = $conn->prepare("
            INSERT INTO returns (id, date, total_amount, total_cost, total_items, delivery_fees, notes, is_using_retail_price)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $now = date('Y-m-d H:i:s');
        $delivery = isset($returnData['delivery_fees']) ? (float)$returnData['delivery_fees'] : 5000;
        $notes = isset($returnData['notes']) ? $returnData['notes'] : '';
        $true = 1;
        $stmt->bind_param("ssddiisi", $return_id, $now, $total_returned_amount, $total_wholesale_cost, $total_items_count, $delivery, $notes, $true);
        $stmt->execute();
        $stmt->close();

        // حفظ العناصر المرتجعة
        foreach ($returnData['items'] as $item) {
            $stmt = $conn->prepare("INSERT INTO return_items (return_id, barcode, name, quantity, sale_price) VALUES (?, ?, ?, ?, ?)");
            $stmt->bind_param("sssid", $return_id, $item['barcode'], $item['name'], $item['quantity'], $item['sale_price']);
            $stmt->execute();
            $stmt->close();
        }

        // حفظ سجل مبيعات سالب
        $type = 'return';
        $negative_amount = -$total_returned_amount;
        $is_return = 1;
        $stmt = $conn->prepare("INSERT INTO sales (date, type, total_price, quantity, notes, is_return) VALUES (?, ?, ?, ?, ?, ?)");
        $stmt->bind_param("ssdisi", $now, $type, $negative_amount, $total_items_count, $notes, $is_return);
        $stmt->execute();
        $stmt->close();

        // تحديث التقرير اليومي
        $today = date('Y-m-d');
        $report = $conn->query("SELECT * FROM daily_reports WHERE date = '$today'");
        if ($report->num_rows > 0) {
            $conn->query("
                UPDATE daily_reports 
                SET sales_total = sales_total - $total_returned_amount,
                    items_sold = items_sold - $total_items_count,
                    returns_total = returns_total + $total_returned_amount,
                    returns_count = returns_count + $total_items_count,
                    net_profit = net_profit - $total_returned_amount
                WHERE date = '$today'
            ");
        } else {
            $conn->query("
                INSERT INTO daily_reports (date, sales_total, items_sold, returns_total, returns_count, net_profit)
                VALUES ('$today', -$total_returned_amount, -$total_items_count, $total_returned_amount, $total_items_count, -$total_returned_amount)
            ");
        }

        $conn->commit();
        $_SESSION['success_message'] = 'تم إضافة الراجع بنجاح وتحديث المبيعات والمخزون';
        header('Location: returns.php');
        exit;
    } catch (Exception $e) {
        $conn->rollback();
        $_SESSION['error_message'] = 'حدث خطأ أثناء معالجة الإرجاع: ' . $e->getMessage();
        header('Location: returns.php');
        exit;
    }
}
// ✅ تعديل مرتجع قائم
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $_POST['action'] === 'update_return') {
    $return_id = $_POST['return_id'];
    $data = json_decode($_POST['data'], true);
    if (!$return_id || !isset($data['items']) || !is_array($data['items'])) {
        echo json_encode(['success' => false, 'message' => 'بيانات غير صالحة']);
        exit;
    }

    $conn->begin_transaction();
    try {
        // 1. استرجاع الكميات القديمة من المخزون
        $stmt = $conn->prepare("SELECT barcode, quantity FROM return_items WHERE return_id = ?");
        $stmt->bind_param("s", $return_id);
        $stmt->execute();
        $result = $stmt->get_result();
        while ($row = $result->fetch_assoc()) {
            $update = $conn->prepare("UPDATE items SET quantity = quantity - ? WHERE barcode = ?");
            $update->bind_param("is", $row['quantity'], $row['barcode']);
            $update->execute();
        }
        $stmt->close();

        // 2. حذف العناصر القديمة
        $conn->query("DELETE FROM return_items WHERE return_id = '$return_id'");

        // 3. إضافة العناصر الجديدة وتحديث المخزون
        $total_items_count = 0;
        $total_returned_amount = 0;
        $total_wholesale_cost = 0;
        foreach ($data['items'] as $item) {
            $barcode = $item['barcode'];
            $quantity = (int)$item['quantity'];
            $price = (float)$item['price'];

            // جلب اسم المنتج وسعر الجملة
            $stmt = $conn->prepare("SELECT name, wholesale_price FROM items WHERE barcode = ?");
            $stmt->bind_param("s", $barcode);
            $stmt->execute();
            $stmt->bind_result($product_name, $wholesale_price);
            $stmt->fetch();
            $stmt->close();

            // التأكد من وجود اسم المنتج
            if (empty($product_name)) {
                $product_name = isset($item['name']) ? $item['name'] : 'منتج غير معروف';
            }

            $total_items_count += $quantity;
            $total_returned_amount += $price * $quantity;
            $total_wholesale_cost += $wholesale_price * $quantity;

            // إضافة العنصر مع الاسم
            $stmt = $conn->prepare("INSERT INTO return_items (return_id, barcode, name, quantity, sale_price) VALUES (?, ?, ?, ?, ?)");
            $stmt->bind_param("sssid", $return_id, $barcode, $product_name, $quantity, $price);
            $stmt->execute();

            // تحديث الكمية في المخزون
            $update = $conn->prepare("UPDATE items SET quantity = quantity + ? WHERE barcode = ?");
            $update->bind_param("is", $quantity, $barcode);
            $update->execute();
        }

        // 4. تحديث جدول returns
        $delivery_fees = isset($data['delivery']['total']) ? (float)$data['delivery']['total'] : 5000;
        $notes = isset($data['notes']) ? $data['notes'] : '';
        $is_using_retail_price = 1;
        $stmt = $conn->prepare("UPDATE returns SET total_amount = ?, total_cost = ?, total_items = ?, delivery_fees = ?, notes = ?, is_using_retail_price = ? WHERE id = ?");
        $stmt->bind_param("ddidiss", $total_returned_amount, $total_wholesale_cost, $total_items_count, $delivery_fees, $notes, $is_using_retail_price, $return_id);
        $stmt->execute();
        $stmt->close();

        // 5. تحديث التقرير اليومي (اختياري: يمكن تحسينه لاحقًا)
        // ...

        $conn->commit();
        echo json_encode(['success' => true, 'message' => 'تم حفظ التعديلات بنجاح.']);
    } catch (Exception $e) {
        $conn->rollback();
        echo json_encode(['success' => false, 'message' => 'حدث خطأ أثناء حفظ التعديلات', 'error' => $e->getMessage()]);
    }
    exit;
}
?>

<!DOCTYPE html>
<html dir="rtl" lang="ar">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>إدارة الرواجع</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <style>
        .sale-card {
            cursor: pointer;
            transition: all 0.3s ease;
            border: 2px solid transparent;
        }
        .sale-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 15px rgba(0,0,0,0.1);
            border-color: #007bff;
        }
        .items-list {
            max-height: 100px;
            overflow-y: auto;
        }
        .nav-tabs .nav-link {
            color: #495057;
        }
        .nav-tabs .nav-link.active {
            background-color: #007bff;
            border-color: #007bff;
            color: white;
        }
        .nav-tabs .nav-link:hover {
            border-color: #007bff;
            color: #007bff;
        }
    </style>
</head>
<body>
    <div class="container-fluid mt-4 px-4">
        <div class="d-flex justify-content-between align-items-center mb-4">
            <div class="d-flex align-items-center gap-3">
                <a href="../index.php" class="btn btn-outline-primary">
                    <i class="fas fa-home me-2"></i>
                    الرئيسية
                </a>
                <h1 class="h3 mb-0"><i class="fas fa-undo me-2"></i>إدارة الرواجع</h1>
            </div>
        </div>
        
        <?php if (isset($_SESSION['success_message'])): ?>
            <div class="alert alert-success alert-dismissible fade show" role="alert">
                <?php 
                echo $_SESSION['success_message'];
                unset($_SESSION['success_message']);
                ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>
        
        <?php if (isset($_SESSION['error_message'])): ?>
            <div class="alert alert-danger alert-dismissible fade show" role="alert">
                <?php 
                echo $_SESSION['error_message'];
                unset($_SESSION['error_message']);
                ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>
        
        <?php if (isset($_GET['error'])): ?>
            <div class="alert alert-danger alert-dismissible fade show" role="alert">
                <?php
                $error = $_GET['error'];
                switch ($error) {
                    case 'save_failed':
                        echo 'فشل في حفظ التغييرات';
                        break;
                    case 'no_items':
                        echo 'لم يتم تحديد أي منتجات للإرجاع';
                        break;
                    default:
                        echo 'حدث خطأ غير معروف';
                }
                ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>
        
        <div class="row">
            <div class="col-md-8">
                <!-- المبيعات المتوفرة للإرجاع -->
                <div class="card">
                    <div class="card-header bg-primary text-white">
                        <h5 class="card-title mb-0"><i class="fas fa-shopping-cart me-2"></i>المبيعات المتوفرة للإرجاع</h5>
                    </div>
                    <div class="card-body">
                        <!-- تبويبات أنواع المبيعات -->
                        <ul class="nav nav-tabs" id="salesTabs" role="tablist">
                            <li class="nav-item" role="presentation">
                                <button class="nav-link active" id="direct-tab" data-bs-toggle="tab" data-bs-target="#direct-sales" type="button" role="tab">
                                    <i class="fas fa-store me-1"></i>البيع المباشر
                                </button>
                            </li>
                            <li class="nav-item" role="presentation">
                                <button class="nav-link" id="delivery-tab" data-bs-toggle="tab" data-bs-target="#delivery-sales" type="button" role="tab">
                                    <i class="fas fa-truck me-1"></i>التوصيل
                                </button>
                            </li>
                            <li class="nav-item" role="presentation">
                                <button class="nav-link" id="wholesale-tab" data-bs-toggle="tab" data-bs-target="#wholesale-sales" type="button" role="tab">
                                    <i class="fas fa-boxes me-1"></i>البيع بالجملة
                                </button>
                            </li>
                        </ul>
                        
                        <div class="tab-content mt-3" id="salesTabContent">
                            <!-- تبويب البيع المباشر -->
                            <div class="tab-pane fade show active" id="direct-sales" role="tabpanel">
                                <div class="row g-3">
                                    <?php
                                    if (!empty($sales['direct'])):
                                        $grouped_direct = [];
                                        foreach ($sales['direct'] as $sale) {
                                            if (!isset($grouped_direct[$sale['id']])) {
                                                $grouped_direct[$sale['id']] = [
                                                    'id' => $sale['id'],
                                                    'date' => $sale['date'],
                                                    'total_price' => $sale['total_price'],
                                                    'items' => []
                                                ];
                                            }
                                            if (!empty($sale['barcode'])) {
                                                $grouped_direct[$sale['id']]['items'][] = [
                                                    'barcode' => $sale['barcode'],
                                                    'name' => $sale['name'],
                                                    'quantity' => $sale['quantity'],
                                                    'price' => $sale['sale_price'] ?: $sale['retail_price']
                                                ];
                                            }
                                        }
                                        foreach ($grouped_direct as $sale):
                                    ?>
                                    <div class="col-md-6 col-lg-4">
                                        <div class="card sale-card h-100" onclick="addSaleToReturn(<?php echo htmlspecialchars(json_encode($sale)); ?>)">
                                            <div class="card-body">
                                                <h6 class="card-title">عملية بيع #<?php echo $sale['id']; ?></h6>
                                                <div class="small mb-2">
                                                    <div class="d-flex justify-content-between">
                                                        <span>التاريخ:</span>
                                                        <span><?php echo date('Y-m-d', strtotime($sale['date'])); ?></span>
                                                    </div>
                                                    <div class="d-flex justify-content-between">
                                                        <span>المجموع:</span>
                                                        <span class="fw-bold"><?php echo number_format($sale['total_price']); ?> د.ع</span>
                                                    </div>
                                                </div>
                                                <div class="items-list">
                                                    <?php foreach ($sale['items'] as $item): ?>
                                                    <div class="small text-muted">
                                                        • <?php echo htmlspecialchars($item['name']); ?> (<?php echo $item['quantity']; ?>)
                                                    </div>
                                                    <?php endforeach; ?>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                    <?php
                                        endforeach;
                                    else:
                                    ?>
                                    <div class="col-12"><p class="text-center text-muted py-3">لا توجد مبيعات مباشرة لعرضها حاليًا.</p></div>
                                    <?php endif; ?>
                                </div>
                            </div>
                            
                            <!-- تبويب التوصيل -->
                            <div class="tab-pane fade" id="delivery-sales" role="tabpanel">
                                <div class="row g-3">
                                    <?php
                                    if (!empty($sales['delivery'])):
                                        $grouped_delivery = [];
                                        foreach ($sales['delivery'] as $sale) {
                                            if (!isset($grouped_delivery[$sale['id']])) {
                                                $grouped_delivery[$sale['id']] = [
                                                    'id' => $sale['id'],
                                                    'date' => $sale['date'],
                                                    'total_price' => $sale['total_price'],
                                                    'items' => []
                                                ];
                                            }
                                            if (!empty($sale['barcode'])) {
                                                $grouped_delivery[$sale['id']]['items'][] = [
                                                    'barcode' => $sale['barcode'],
                                                    'name' => $sale['name'],
                                                    'quantity' => $sale['quantity'],
                                                    'price' => $sale['sale_price']
                                                ];
                                            }
                                        }
                                        foreach ($grouped_delivery as $sale):
                                    ?>
                                    <div class="col-md-6 col-lg-4">
                                        <div class="card sale-card h-100" onclick="addSaleToReturn(<?php echo htmlspecialchars(json_encode($sale)); ?>)">
                                            <div class="card-body">
                                                <h6 class="card-title">طلب توصيل #<?php echo $sale['id']; ?></h6>
                                                <div class="small mb-2">
                                                    <div class="d-flex justify-content-between">
                                                        <span>التاريخ:</span>
                                                        <span><?php echo date('Y-m-d', strtotime($sale['date'])); ?></span>
                                                    </div>
                                                    <div class="d-flex justify-content-between">
                                                        <span>المجموع:</span>
                                                        <span class="fw-bold"><?php echo number_format($sale['total_price']); ?> د.ع</span>
                                                    </div>
                                                </div>
                                                <div class="items-list">
                                                    <?php foreach ($sale['items'] as $item): ?>
                                                    <div class="small text-muted">
                                                        • <?php echo htmlspecialchars($item['name']); ?> (<?php echo $item['quantity']; ?>)
                                                    </div>
                                                    <?php endforeach; ?>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                    <?php
                                        endforeach;
                                    else:
                                    ?>
                                    <div class="col-12"><p class="text-center text-muted py-3">لا توجد طلبات توصيل لعرضها حاليًا.</p></div>
                                    <?php endif; ?>
                                </div>
                            </div>
                            
                            <!-- تبويب البيع بالجملة -->
                            <div class="tab-pane fade" id="wholesale-sales" role="tabpanel">
                                <div class="row g-3">
                                    <?php
                                    if (!empty($sales['wholesale'])):
                                        $grouped_wholesale = [];
                                        foreach ($sales['wholesale'] as $sale) {
                                            if (!isset($grouped_wholesale[$sale['id']])) {
                                                $grouped_wholesale[$sale['id']] = [
                                                    'id' => $sale['id'],
                                                    'date' => $sale['date'],
                                                    'total_price' => $sale['total_price'],
                                                    'customer_name' => $sale['customer_name'],
                                                    'items' => []
                                                ];
                                            }
                                            if (!empty($sale['barcode'])) {
                                                $grouped_wholesale[$sale['id']]['items'][] = [
                                                    'barcode' => $sale['barcode'],
                                                    'name' => $sale['name'],
                                                    'quantity' => $sale['quantity'],
                                                    'price' => $sale['sale_price']
                                                ];
                                            }
                                        }
                                        foreach ($grouped_wholesale as $sale):
                                    ?>
                                    <div class="col-md-6 col-lg-4">
                                        <div class="card sale-card h-100" onclick="addSaleToReturn(<?php echo htmlspecialchars(json_encode($sale)); ?>)">
                                            <div class="card-body">
                                                <h6 class="card-title">بيع جملة #<?php echo $sale['id']; ?></h6>
                                                <div class="small mb-2">
                                                    <div class="d-flex justify-content-between">
                                                        <span>التاريخ:</span>
                                                        <span><?php echo date('Y-m-d', strtotime($sale['date'])); ?></span>
                                                    </div>
                                                    <?php if (!empty($sale['customer_name'])): ?>
                                                    <div class="d-flex justify-content-between">
                                                        <span>العميل:</span>
                                                        <span><?php echo htmlspecialchars($sale['customer_name']); ?></span>
                                                    </div>
                                                    <?php endif; ?>
                                                    <div class="d-flex justify-content-between">
                                                        <span>المجموع:</span>
                                                        <span class="fw-bold"><?php echo number_format($sale['total_price']); ?> د.ع</span>
                                                    </div>
                                                </div>
                                                <div class="items-list">
                                                    <?php foreach ($sale['items'] as $item): ?>
                                                    <div class="small text-muted">
                                                        • <?php echo htmlspecialchars($item['name']); ?> (<?php echo $item['quantity']; ?>)
                                                    </div>
                                                    <?php endforeach; ?>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                    <?php
                                        endforeach;
                                    else:
                                    ?>
                                    <div class="col-12"><p class="text-center text-muted py-3">لا توجد مبيعات جملة لعرضها حاليًا.</p></div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                
                <!-- جدول الرواجع -->
                <div class="card mt-4">
                    <div class="card-header bg-info text-white">
                        <h5 class="card-title mb-0"><i class="fas fa-history me-2"></i>سجل الرواجع</h5>
                    </div>
                    <div class="card-body">
                        <div class="table-responsive">
                            <table class="table table-hover">
                                <thead>
                                    <tr>
                                        <th>التاريخ</th>
                                        <th>المنتجات</th>
                                        <th>المجموع</th>
                                        <th>الإجراءات</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php
                                    if (isset($returns['returns'])) {
                                        foreach ($returns['returns'] as $key => $return) {
                                            // ضمان وجود معرف فريد لكل سجل
                                            if (!isset($return['id'])) {
                                                $return['id'] = $key;
                                            }
                                            $itemsList = [];
                                            foreach ($return['items'] as $item) {
                                                $itemsList[] = $item['name'] . ' (' . $item['quantity'] . ')';
                                            }
                                    ?>
                                    <tr>
                                        <td><?php echo date('Y-m-d H:i', strtotime($return['date'])); ?></td>
                                        <td>
                                            <div class="small">
                                                <?php foreach ($return['items'] as $item): ?>
                                                <div class="mb-1">
                                                    <strong><?php echo isset($item['name']) && !empty($item['name']) ? htmlspecialchars($item['name']) : 'منتج غير معروف'; ?></strong>
                                                    <br>
                                                    <small class="text-muted">
                                                        الباركود: <?php echo htmlspecialchars($item['barcode'] ?? 'غير متوفر'); ?>
                                                        <br>
                                                        <?php echo number_format($item['price'] ?? 0); ?> د.ع × <?php echo $item['quantity'] ?? 0; ?> = 
                                                        <?php echo number_format(($item['price'] ?? 0) * ($item['quantity'] ?? 0)); ?> د.ع
                                                    </small>
                                                </div>
                                                <?php endforeach; ?>
                                                <div class="mt-2 fw-bold text-primary">
                                                    المجموع الكلي: <?php echo number_format($return['total'] ?? 0); ?> د.ع
                                                </div>
                                            </div>
                                        </td>
                                        <td class="fw-bold"><?php echo number_format($return['total'] ?? 0); ?> د.ع</td>
                                        <td>
                                            <button type="button" class="btn btn-info btn-sm" onclick='showReturnDetails(<?php echo json_encode($return, JSON_UNESCAPED_UNICODE); ?>)'>
                                                <i class="fas fa-eye"></i> عرض التفاصيل
                                            </button>
                                        </td>
                                    </tr>
                                    <?php
                                        }
                                    }
                                    ?>
        <div class="modal fade" id="returnDetailsModal" tabindex="-1" aria-labelledby="returnDetailsModalLabel" aria-hidden="true">
            <div class="modal-dialog modal-lg">
                <div class="modal-content">
                    <div class="modal-header bg-info text-white">
                        <h5 class="modal-title" id="returnDetailsModalLabel"><i class="fas fa-info-circle me-2"></i>تفاصيل المرتجع</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body" id="returnDetailsBody">
                        <!-- سيتم تعبئته ديناميكياً -->
                    </div>
                </div>
            </div>
        </div>
    <script>
    function showReturnDetails(returnData) {
        let html = `<div class="mb-3">
            <strong>تاريخ المرتجع:</strong> ${returnData.date}<br>
            <strong>المجموع الكلي:</strong> ${formatPrice(returnData.total)}<br>
            <strong>ملاحظات:</strong> ${returnData.notes ? returnData.notes : 'لا توجد'}
        </div>`;
        html += `<table class="table table-bordered">
            <thead><tr><th>الباركود</th><th>اسم المنتج</th><th>الكمية</th><th>السعر</th><th>المجموع</th></tr></thead><tbody>`;
        returnData.items.forEach(item => {
            html += `<tr>
                <td>${item.barcode}</td>
                <td>${item.name}</td>
                <td>${item.quantity}</td>
                <td>${formatPrice(item.price)}</td>
                <td>${formatPrice(item.price * item.quantity)}</td>
            </tr>`;
        });
        html += `</tbody></table>`;
        document.getElementById('returnDetailsBody').innerHTML = html;
        const modal = new bootstrap.Modal(document.getElementById('returnDetailsModal'));
        modal.show();
    }
    </script>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
            
            <div class="col-md-4">
                <!-- نموذج إرجاع المنتجات -->
                <div class="card mb-3">
                    <div class="card-body">
                        <div class="input-group">
                            <input type="text" id="barcodeInput" class="form-control text-start" placeholder="امسح الباركود" autofocus>
                            <span class="input-group-text"><i class="fas fa-barcode"></i></span>
                        </div>
                    </div>
                </div>

                <div class="card">
                    <div class="card-header bg-success text-white d-flex justify-content-between align-items-center">
                        <h5 class="card-title mb-0"><i class="fas fa-undo me-2"></i>إرجاع منتجات</h5>
                        <div>
                            <span class="badge bg-light text-dark fs-6 me-2">مجموع المنتجات: <span id="totalAmount">0</span></span>
                            <span class="badge bg-success text-white fs-6">المجموع الكلي: <span id="grandTotal">0</span></span>
                        </div>
                    </div>
                    <div class="card-body">
                        <form method="POST" id="returnForm">
                            <input type="hidden" name="action" value="add_return">
                            <input type="hidden" name="itemsData" id="itemsData" value="[]">
                            
                            <div class="table-responsive mb-3">
                                <table class="table table-sm" id="selectedItemsTable">
                                    <thead>
                                        <tr>
                                            <th>الباركود</th>
                                            <th>اسم المنتج</th>
                                            <th>الكمية</th>
                                            <th>السعر</th>
                                            <th>المجموع</th>
                                            <th>الإجراءات</th>
                                        </tr>
                                    </thead>
                                    <tbody></tbody>
                                </table>
                            </div>
                            

                            <button type="button" class="btn btn-success w-100" onclick="submitReturn()" id="submitBtn">
                                <i class="fas fa-check-circle me-2"></i>تنفيذ الإرجاع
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

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        // تعريف أسعار التوصيل الافتراضية (يمكنك تعديلها حسب الحاجة)
        const JS_BAGHDAD_DELIVERY_RATE = 0;
        const JS_PROVINCE_DELIVERY_RATE = 0;
        console.log('Returns page JavaScript starting...');
        let selectedItems = [];
        const salesData = <?php echo json_encode($sales); ?>;
        console.log('All sales data loaded into JS:', JSON.parse(JSON.stringify(salesData)));
        
        function formatPrice(price) {
            return new Intl.NumberFormat('ar-IQ').format(price) + ' د.ع';
        }

        // إضافة عملية بيع للإرجاع
        function addSaleToReturn(sale) {
            console.log('addSaleToReturn called with sale:', sale);
            if (!sale || !sale.items || sale.items.length === 0) {
                alert('لا توجد منتجات في هذه العملية للإرجاع');
                return;
            }

            // تحديد نوع المصدر بناءً على تبويب البيع
            let source_type = '';
            let source_id = sale.id;
            if (sale.hasOwnProperty('customer_name')) {
                source_type = 'wholesale';
            } else if (sale.hasOwnProperty('total_price') && sale.items.length > 0) {
                if (document.getElementById('delivery-sales').classList.contains('active')) {
                    source_type = 'delivery';
                    // إذا كان هناك delivery_order_id استخدمه كمصدر
                    if (sale.delivery_order_id) {
                        source_id = sale.delivery_order_id;
                    }
                } else {
                    source_type = 'direct';
                }
            }
            // تأكيد أن source_id نص في حالة التوصيل
            if (source_type === 'delivery' && typeof source_id !== 'string') {
                source_id = String(source_id);
            }

    // أضف كل المنتجات في الطلب للمرتجعات مباشرة مع الكمية المباعة
    sale.items.forEach(item => {
        const existingItem = selectedItems.find(selected => selected.barcode === item.barcode && selected.source_type === source_type && selected.source_id === source_id);
        let itemQty = parseInt(item.quantity) > 0 ? parseInt(item.quantity) : 1;
        if (existingItem) {
            existingItem.quantity = itemQty; // ضبط الكمية للمباعة
        } else {
            selectedItems.push({
                barcode: item.barcode,
                name: item.name,
                quantity: itemQty,
                price: parseFloat(item.price),
                source_type: source_type,
                source_id: source_id
            });
        }
    });
    updateTable();
        }
        
        function formatPrice(price) {
            return new Intl.NumberFormat('ar-IQ').format(price) + ' د.ع';
        }

        document.addEventListener('DOMContentLoaded', function() {
            console.log('DOMContentLoaded event fired. Script execution started.');
            // إخفاء رسائل النجاح تلقائياً
            setTimeout(() => {
                try {
                    const alerts = document.querySelectorAll('.alert');
                    alerts.forEach(alert => {
                        if (typeof bootstrap !== 'undefined' && typeof bootstrap.Alert === 'function') {
                            const bsAlert = new bootstrap.Alert(alert);
                            bsAlert.close();
                        } else {
                            console.warn('Bootstrap Alert component not available for auto-closing alerts.');
                        }
                    });
                } catch (e) {
                    console.error('Error auto-closing alerts:', e);
                }
            }, 3000);

            // معالجة إدخال الباركود - البحث في المبيعات
            const barcodeInput = document.getElementById('barcodeInput');
            if (barcodeInput) {
                console.log('barcodeInput element FOUND:', barcodeInput);
                let lastBarcode = '';
                let barcodeBuffer = '';
                let lastKeypressTime = 0;
                
                barcodeInput.addEventListener('input', function(e) {
                    const currentTime = new Date().getTime();
                    const barcode = this.value.trim();
                    
                    // If there's a significant delay between keypresses, reset the buffer
                    if (currentTime - lastKeypressTime > 100) {
                        barcodeBuffer = '';
                    }
                    
                    barcodeBuffer += e.data || '';
                    lastKeypressTime = currentTime;
                    
                    // Most barcode scanners have a minimum length (usually 4-8 characters)
                    // and they send the complete barcode very quickly
                    if (barcode.length >= 4 && barcode !== lastBarcode) {
                        // البحث في جميع المبيعات عن الباركود
                        let foundItem = null;
                        Object.keys(salesData).forEach(saleType => {
                            if (!foundItem && salesData[saleType]) {
                                const sale = salesData[saleType].find(s => 
                                    s.items && s.items.some(item => String(item.barcode).trim() === barcode)
                                );
                                if (sale) {
                                    foundItem = sale.items.find(item => String(item.barcode).trim() === barcode);
                                }
                            }
                        });
                        
                        if (foundItem) {
                            addItemToReturn(foundItem);
                            lastBarcode = barcode;
                            setTimeout(() => { this.value = ''; lastBarcode = ''; }, 100);
                        } else {
                            alert('لم يتم العثور على هذا المنتج في المبيعات');
                        }
                    }
                });
            } else {
                console.error('CRITICAL: barcodeInput element NOT FOUND! Barcode scanning will not work.');
            }
        });

        // إضافة منتج واحد للإرجاع
        function addItemToReturn(item) {
            console.log('addItemToReturn called with item:', item);
            
            if (!item || !item.barcode) {
                console.error('addItemToReturn: item is missing or invalid');
                return;
            }

            try {
                const existingItem = selectedItems.find(selected => selected.barcode === item.barcode);
                
                if (existingItem) {
                    existingItem.quantity++;
                } else {
                    selectedItems.push({
                        barcode: item.barcode,
                        name: item.name,
                        quantity: 1,
                        price: parseFloat(item.price)
                    });
                }
                
                updateTable();
            } catch (e) {
                console.error('Error in addItemToReturn:', e);
            }
        }

        function removeItem(barcode) {
            selectedItems = selectedItems.filter(item => item.barcode !== barcode);
            updateTable();
        }

        function updateQuantity(barcode, newQuantity) {
            const item = selectedItems.find(item => item.barcode === barcode);
            if (item && parseInt(newQuantity) > 0) {
                // تحقق من الكمية المباعة
                let soldQty = 0;
                if (item.source_type && item.source_id) {
                    let salesArr = [];
                    if (item.source_type === 'direct' || item.source_type === 'wholesale') {
                        salesArr = salesData[item.source_type].filter(s => s.id == item.source_id);
                    } else if (item.source_type === 'delivery') {
                        salesArr = salesData['delivery'].filter(s => s.id == item.source_id || s.delivery_order_id == item.source_id);
                    }
                    salesArr.forEach(sale => {
                        if (sale.barcode === item.barcode) {
                            soldQty += parseInt(sale.quantity);
                        } else if (sale.items) {
                            sale.items.forEach(si => {
                                if (si.barcode === item.barcode) {
                                    soldQty += parseInt(si.quantity);
                                }
                            });
                        }
                    });
                }
                if (parseInt(newQuantity) > soldQty) {
                    if (typeof Swal !== 'undefined') {
                        Swal.fire({
                            icon: 'error',
                            title: 'تنبيه!',
                            html: `لا يمكن إرجاع كمية أكبر من الكمية المباعة للمنتج:<br><b>${item.barcode}</b><br>المباع: <b>${soldQty}</b>، المطلوب إرجاعه: <b>${newQuantity}</b>`,
                            confirmButtonText: 'موافق'
                        });
                    } else {
                        alert('لا يمكن إرجاع كمية أكبر من الكمية المباعة!');
                    }
                    return;
                }
                item.quantity = parseInt(newQuantity);
                updateTable();
            }
        }

        function updateTotal() {
            let productsTotal = 0;
            selectedItems.forEach(item => {
                productsTotal += parseFloat(item.price) * parseInt(item.quantity);
            });
            
            document.getElementById('totalAmount').textContent = formatPrice(productsTotal);
            document.getElementById('grandTotal').textContent = formatPrice(productsTotal);
        }

        function updateTable() {
            const tbody = document.getElementById('selectedItemsTable').getElementsByTagName('tbody')[0];
            if (!tbody) {
                // إنشاء الجدول إذا لم يكن موجوداً
                const table = document.getElementById('selectedItemsTable');
                table.innerHTML = `
                    <thead>
                        <tr>
                            <th>المنتج</th>
                            <th>الكمية</th>
                            <th>السعر</th>
                            <th>المجموع</th>
                            <th>إجراءات</th>
                        </tr>
                    </thead>
                    <tbody></tbody>
                `;
            }

            const tableBody = document.getElementById('selectedItemsTable').getElementsByTagName('tbody')[0];
            let total = 0;

            // حساب مجموع المنتجات
            tableBody.innerHTML = selectedItems.map(item => {
                const itemTotal = parseFloat(item.price) * parseInt(item.quantity);
                total += itemTotal;
                return `
                    <tr>
                        <td>
                            <div class="fw-bold">${item.name}</div>
                            <small class="text-muted">${item.barcode}</small>
                        </td>
                        <td>
                            <input type="number" class="form-control form-control-sm" 
                                   value="${item.quantity}" min="1"
                                   onchange="updateQuantity('${item.barcode}', this.value)">
                        </td>
                        <td>${formatPrice(item.price)}</td>
                        <td class="fw-bold">${formatPrice(itemTotal)}</td>
                        <td>
                            <button type="button" class="btn btn-sm btn-danger" 
                                    onclick="removeItem('${item.barcode}')">
                                <i class="fas fa-trash"></i>
                            </button>
                        </td>
                    </tr>
                `;
            }).join('');

            // تحديث المجموع
            document.getElementById('totalAmount').textContent = formatPrice(total);
            document.getElementById('grandTotal').textContent = formatPrice(total);
            
            const submitBtn = document.getElementById('submitBtn');
            if (submitBtn) {
                submitBtn.disabled = selectedItems.length === 0;
            }
        }

        function submitReturn() {
            if (selectedItems.length === 0) {
                alert('الرجاء إضافة منتجات للإرجاع');
                return;
            }

            // إنشاء محتوى نافذة التأكيد
            let confirmationContent = `
                <div class="text-center mb-3">
                    <h5>تأكيد عملية الإرجاع</h5>
                    <p class="text-muted">هل أنت متأكد من إرجاع المنتجات التالية؟</p>
                </div>
                <div class="table-responsive mb-3">
                    <table class="table table-sm table-bordered">
                        <thead class="table-light">
                            <tr>
                                <th>المنتج</th>
                                <th>الكمية</th>
                                <th>السعر</th>
                                <th>المجموع</th>
                            </tr>
                        </thead>
                        <tbody>
            `;
            
            let total = 0;
            selectedItems.forEach(item => {
                const itemTotal = parseFloat(item.price) * parseInt(item.quantity);
                total += itemTotal;
                confirmationContent += `
                    <tr>
                        <td><strong>${item.name}</strong><br><small class="text-muted">${item.barcode}</small></td>
                        <td class="text-center">${item.quantity}</td>
                        <td class="text-center">${formatPrice(item.price)}</td>
                        <td class="text-center"><strong>${formatPrice(itemTotal)}</strong></td>
                    </tr>
                `;
            });
            
            confirmationContent += `
                        </tbody>
                        <tfoot class="table-warning">
                            <tr>
                                <th colspan="3" class="text-end">المجموع الكلي:</th>
                                <th class="text-center">${formatPrice(total)}</th>
                            </tr>
                        </tfoot>
                    </table>
                </div>
                <div class="alert alert-info">
                    <i class="fas fa-info-circle me-2"></i>
                    سيتم إضافة هذه المنتجات إلى المخزون وخصم قيمتها من المبيعات
                </div>
            `;

            // عرض نافذة التأكيد باستخدام SweetAlert2 أو Modal
            if (typeof Swal !== 'undefined') {
                Swal.fire({
                    html: confirmationContent,
                    icon: 'question',
                    showCancelButton: true,
                    confirmButtonColor: '#28a745',
                    cancelButtonColor: '#dc3545',
                    confirmButtonText: '<i class="fas fa-check me-1"></i>تأكيد الإرجاع',
                    cancelButtonText: '<i class="fas fa-times me-1"></i>إلغاء',
                    width: '600px',
                    customClass: {
                        popup: 'text-end'
                    }
                }).then((result) => {
                    if (result.isConfirmed) {
                        processReturn();
                    }
                });
            } else {
                // إذا لم يكن SweetAlert2 متوفراً، استخدم Modal Bootstrap
                showConfirmationModal(confirmationContent);
            }
        }

        function processReturn() {
            // تحقق من الكمية قبل الإرسال
            for (const item of selectedItems) {
                let soldQty = 0;
                if (item.source_type && item.source_id) {
                    let salesArr = [];
                    if (item.source_type === 'direct' || item.source_type === 'wholesale') {
                        salesArr = salesData[item.source_type].filter(s => s.id == item.source_id);
                    } else if (item.source_type === 'delivery') {
                        salesArr = salesData['delivery'].filter(s => s.id == item.source_id || s.delivery_order_id == item.source_id);
                    }
                    salesArr.forEach(sale => {
                        if (sale.barcode === item.barcode) {
                            soldQty += parseInt(sale.quantity);
                        } else if (sale.items) {
                            sale.items.forEach(si => {
                                if (si.barcode === item.barcode) {
                                    soldQty += parseInt(si.quantity);
                                }
                            });
                        }
                    });
                }
                if (parseInt(item.quantity) > soldQty) {
                    if (typeof Swal !== 'undefined') {
                        Swal.fire({
                            icon: 'error',
                            title: 'تنبيه!',
                            html: `لا يمكن إرجاع كمية أكبر من الكمية المباعة للمنتج:<br><b>${item.barcode}</b><br>المباع: <b>${soldQty}</b>، المطلوب إرجاعه: <b>${item.quantity}</b>`,
                            confirmButtonText: 'موافق'
                        });
                    } else {
                        alert('لا يمكن إرجاع كمية أكبر من الكمية المباعة!');
                    }
                    return;
                }
            }
            // تحديث البيانات قبل الإرسال
            const itemsToSubmit = selectedItems.map(item => {
                console.log('[إرسال مرتجع] barcode:', item.barcode, '| source_type:', item.source_type, '| source_id:', item.source_id);
                return {
                    barcode: item.barcode,
                    name: item.name,
                    quantity: parseInt(item.quantity),
                    price: parseFloat(item.price),
                    source_type: item.source_type,
                    source_id: item.source_id
                };
            });

            // حساب المجموع
            let total = 0;
            selectedItems.forEach(item => {
                total += parseFloat(item.price) * parseInt(item.quantity);
            });

            document.getElementById('itemsData').value = JSON.stringify({
                items: itemsToSubmit,
                total: total
            });

            document.getElementById('returnForm').submit();
        }

        function showConfirmationModal(content) {
            // إنشاء Modal إذا لم يكن موجوداً
            let modal = document.getElementById('confirmReturnModal');
            if (!modal) {
                modal = document.createElement('div');
                modal.className = 'modal fade';
                modal.id = 'confirmReturnModal';
                modal.setAttribute('tabindex', '-1');
                modal.innerHTML = `
                    <div class="modal-dialog modal-lg">
                        <div class="modal-content">
                            <div class="modal-header bg-warning text-dark">
                                <h5 class="modal-title"><i class="fas fa-exclamation-triangle me-2"></i>تأكيد الإرجاع</h5>
                                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                            </div>
                            <div class="modal-body" id="confirmModalBody">
                            </div>
                            <div class="modal-footer">
                                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
                                    <i class="fas fa-times me-1"></i>إلغاء
                                </button>
                                <button type="button" class="btn btn-success" onclick="processReturn(); bootstrap.Modal.getInstance(document.getElementById('confirmReturnModal')).hide();">
                                    <i class="fas fa-check me-1"></i>تأكيد الإرجاع
                                </button>
                            </div>
                        </div>
                    </div>
                `;
                document.body.appendChild(modal);
            }

            // تحديث محتوى Modal
            document.getElementById('confirmModalBody').innerHTML = content;
            
            // عرض Modal
            const bootstrapModal = new bootstrap.Modal(modal);
            bootstrapModal.show();
        }

        // ...existing code...


// (formatPrice function is assumed to be defined earlier in the script)
// If not, it should be defined here:
/*
function formatPrice(price) {
    if (typeof price !== 'number') price = Number(price) || 0;
    return new Intl.NumberFormat('ar-IQ', { style: 'currency', currency: 'IQD', minimumFractionDigits: 0, maximumFractionDigits: 0 }).format(price);
}
*/

function parsePrice(formattedPrice) {
    if (typeof formattedPrice !== 'string') return 0;
    let priceStr = formattedPrice.replace(/[٠١٢٣٤٥٦٧٨٩]/g, d => d.charCodeAt(0) - 1632);
    priceStr = priceStr.replace(/د\.ع\.?/g, "").replace(/[٬,]/g, "").trim();
    priceStr = priceStr.replace(/٫/g, ".");
    const price = parseFloat(priceStr);
    if (isNaN(price)) {
        console.error("ParsePrice Error: Could not parse '" + formattedPrice + "' to a number. Cleaned string: '" + priceStr + "'");
        return 0;
    }
    return price;
}

function calculateDeliveryCost(baghdadCount, provinceCount) {
    return (Number(baghdadCount) * JS_BAGHDAD_DELIVERY_RATE) + (Number(provinceCount) * JS_PROVINCE_DELIVERY_RATE);
}

function extractWholesalePrice(cell) {
    // جلب السعر من data-price في صف المنتج
    const row = cell.closest('tr');
    if (row && row.hasAttribute('data-price')) {
        const price = parseFloat(row.getAttribute('data-price'));
        if (!isNaN(price)) return price;
    }
    // fallback القديم
    const divs = cell.querySelectorAll('div');
    let price = 0;
    divs.forEach(div => {
        if (div.textContent.includes('سعر الجملة')) {
            const match = div.textContent.match(/([\d,\.]+)/);
            if (match) price = parseFloat(match[1].replace(/,/g, ''));
        }
    });
    if (!price) {
        const match = cell.textContent.match(/([\d,\.]+)/);
        if (match) price = parseFloat(match[1].replace(/,/g, ''));
    }
    return price;
}

function updateEditedItemQuantity(inputElement) {
    const row = inputElement.closest('tr');
    if (!row) return;

    const quantity = parseInt(inputElement.value) || 0;
    // Use extractWholesalePrice to get the price
    const price = extractWholesalePrice(row.cells[2]);
    const itemTotal = price * quantity;

    const totalCell = row.cells[3]; // خلية مجموع السلعة هي الخلية الرابعة
    if (totalCell) {
        totalCell.textContent = formatPrice(itemTotal);
    }
    updateEditedTotals();
}

function updateEditedTotals() {
    let productsTotal = 0;
    document.querySelectorAll('#editReturnModal tbody tr').forEach(row => {
        const quantityInput = row.cells[1].querySelector('.edit-quantity');
        const quantity = parseInt(quantityInput.value) || 0;
        // Use extractWholesalePrice to get the price
        const price = extractWholesalePrice(row.cells[2]);
        productsTotal += price * quantity;
    });

    // Safely get delivery input values if they exist
    let baghdadCount = 0, provinceCount = 0;
    const baghdadInput = document.getElementById('editBaghdadDelivery');
    const provinceInput = document.getElementById('editProvinceDelivery');
    if (baghdadInput) baghdadCount = parseInt(baghdadInput.value) || 0;
    if (provinceInput) provinceCount = parseInt(provinceInput.value) || 0;
    const deliveryTotal = calculateDeliveryCost(baghdadCount, provinceCount);
    const grandTotal = productsTotal + deliveryTotal;

    const productsTotalElem = document.getElementById('editProductsTotal');
    const deliveryTotalElem = document.getElementById('editDeliveryTotal');
    const grandTotalElem = document.getElementById('editGrandTotal');
    if (productsTotalElem) productsTotalElem.textContent = formatPrice(productsTotal);
    if (deliveryTotalElem) deliveryTotalElem.textContent = formatPrice(deliveryTotal);
    if (grandTotalElem) grandTotalElem.textContent = formatPrice(grandTotal);
}

function updateEditedDelivery() {
    updateEditedTotals(); // Recalculate all totals when delivery counts change
}

function removeEditedItem(button) {
    const row = button.closest('tr');
    if (row) {
        row.remove();
        updateEditedTotals();
    }
}

function saveReturnChanges() {
    const modalElement = document.getElementById('editReturnModal');
    const returnId = modalElement.getAttribute('data-return-id'); 

    // Safely get delivery input values if they exist
    let baghdadCount = 0, provinceCount = 0;
    const baghdadInput = document.getElementById('editBaghdadDelivery');
    const provinceInput = document.getElementById('editProvinceDelivery');
    if (baghdadInput) baghdadCount = parseInt(baghdadInput.value) || 0;
    if (provinceInput) provinceCount = parseInt(provinceInput.value) || 0;

    const editedData = {
        id: returnId,
        items: [],
        delivery: {
            baghdad: baghdadCount,
            province: provinceCount,
            total: 0 // Will be recalculated
        },
        productsTotal: 0, // Will be recalculated
        grandTotal: 0 // Will be recalculated
    };

    let currentProductsTotal = 0;
    document.querySelectorAll('#editReturnModal tbody tr').forEach(row => {
        const name = row.cells[0].textContent;
        const quantityInput = row.cells[1].querySelector('.edit-quantity');
        const quantity = parseInt(quantityInput.value) || 0;
        // Use extractWholesalePrice to get the price
        const price = extractWholesalePrice(row.cells[2]);
        const barcode = row.getAttribute('data-barcode'); // الحصول على الباركود من السمة

        if (quantity > 0) {
            const itemTotal = price * quantity;
            editedData.items.push({
                name: name,
                barcode: barcode, // تضمين الباركود في البيانات المرسلة
                quantity: quantity,
                price: price,
                total: itemTotal
            });
            currentProductsTotal += itemTotal;
        }
    });

    editedData.productsTotal = currentProductsTotal;
    editedData.delivery.total = calculateDeliveryCost(editedData.delivery.baghdad, editedData.delivery.province);
    editedData.grandTotal = editedData.productsTotal + editedData.delivery.total;

    const formData = new FormData();
    formData.append('action', 'update_return');
    formData.append('return_id', returnId);
    formData.append('data', JSON.stringify(editedData)); // Send the whole editedData object

    fetch(window.location.href, {
        method: 'POST',
        body: formData
    })
    .then(async response => {
        let text = await response.text();
        let data;
        try {
            data = JSON.parse(text);
        } catch (e) {
            // If not JSON, show a user-friendly error
            console.error('Raw response (not JSON):', text);
            Swal.fire('خطأ فني!', 'الاستجابة من السيرفر غير صالحة (ليست JSON). يرجى مراجعة الكونسول لمزيد من التفاصيل.', 'error');
            return;
        }
        if (data.success) {
            Swal.fire({
                title: 'تم الحفظ!',
                text: data.message || 'تم حفظ التعديلات بنجاح.',
                icon: 'success',
                allowOutsideClick: false
            }).then(() => {
                // إعادة تحميل الصفحة من السيرفر والتأكد من تحديث الذاكرة المؤقتة
                window.location.href = window.location.href.split('?')[0] + '?t=' + new Date().getTime();
            });
        } else {
            Swal.fire('خطأ!', data.message || 'حدث خطأ أثناء حفظ التعديلات: ' + (data.error || ''), 'error');
        }
    })
    .catch(error => {
        console.error('Error saving return changes:', error);
        Swal.fire('خطأ فني!', 'حدث خطأ فني أثناء محاولة حفظ التعديلات.', 'error');
    });

    const bootstrapModalInstance = bootstrap.Modal.getInstance(modalElement);
    if (bootstrapModalInstance) {
        bootstrapModalInstance.hide();
    }
}


        function deleteReturn(returnId) {
            Swal.fire({
                title: 'تأكيد حذف الراجع',
                text: `هل أنت متأكد من حذف الراجع بالكامل (ID: ${returnId})؟ لا يمكن التراجع عن هذا الإجراء.`,
                icon: 'warning',
                showCancelButton: true,
                confirmButtonColor: '#d33',
                cancelButtonColor: '#3085d6',
                confirmButtonText: 'نعم، احذفه!',
                cancelButtonText: 'إلغاء',
                customClass: {
                    popup: 'rtl-sweetalert' // لتطبيق التنسيق من اليمين لليسار إذا لزم الأمر
                }
            }).then((result) => {
                if (result.isConfirmed) {
                    const formData = new FormData();
                    formData.append('action', 'delete_return');
                    formData.append('return_id', returnId);

                    fetch(window.location.href, { // أو المسار الصحيح لـ returns.php
                        method: 'POST',
                        body: formData
                    })
                    .then(response => response.json())
                    .then(data => {
                        if (data.success) {
                            Swal.fire(
                                'تم الحذف!',
                                data.message || 'تم حذف الراجع بنجاح.',
                                'success'
                            ).then(() => {
                                location.reload(); // إعادة تحميل الصفحة لإظهار التغييرات
                            });
                        } else {
                            Swal.fire(
                                'خطأ!',
                                data.message || 'حدث خطأ أثناء محاولة حذف الراجع.',
                                'error'
                            );
                        }
                    })
                    .catch(error => {
                        console.error('Error deleting return:', error);
                        Swal.fire(
                            'خطأ فني!',
                            'حدث خطأ فني أثناء محاولة حذف الراجع.',
                            'error'
                        );
                    });
                }
            });
        }
    </script>
</body>
</html>
<?php $conn->close(); ?>
