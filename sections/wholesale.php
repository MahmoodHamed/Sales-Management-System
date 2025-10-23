<?php


session_start();
require_once '../includes/config.php';
require_once '../includes/db.php';

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);


$conn = dbConnect();


// التحقق من صلاحية المستخدم
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'wholesale') {
    header('Location: ../index.php');
    exit;
}

// معالجة الطلبات POST
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {

    // 🟧 البيع بالجملة
    if ($_POST['action'] === 'wholesale_sale') {
        $selectedItems = json_decode($_POST['itemsData'], true);

        if (empty($selectedItems)) {
            header('Location: wholesale.php?error=empty');
            exit;
        }

        $success = true;

        // تحقق من توفر الكمية لكل منتج
        foreach ($selectedItems as $selectedItem) {
            $stmt = $conn->prepare("SELECT quantity FROM items WHERE barcode = ?");
            $stmt->bind_param('s', $selectedItem['barcode']);
            $stmt->execute();
            $stmt->bind_result($availableQty);
            if ($stmt->fetch()) {
                if ($availableQty < $selectedItem['quantity']) {
                    $success = false;
                    break;
                }
            } else {
                $success = false;
                break;
            }
            $stmt->close();
        }

        if (!$success) {
            header('Location: wholesale.php?error=quantity');
            exit;
        }

        // تحديث البيانات بداخل معاملة
        $conn->begin_transaction();

        try {
            // إنشاء مبيعة جديدة (سجل رئيسي)
            $type = 'wholesale';
            $customer_name = $_POST['customer_name'] ?? 'غير محدد';
            $customer_phone = $_POST['customer_phone'] ?? '';
            $date = date('Y-m-d H:i:s');
            $totalSale = 0;
            $totalQuantity = 0;
            
            // حساب المجموع الكلي
            foreach ($selectedItems as $item) {
                $totalSale += $item['quantity'] * $item['price'];
                $totalQuantity += $item['quantity'];
            }
            
            // إدخال السجل الرئيسي للمبيعة
            $insertSaleStmt = $conn->prepare("
                INSERT INTO sales (
                    total_price, quantity, type, customer_name, customer_phone, date
                ) VALUES (?, ?, ?, ?, ?, ?)
            ");
            
            $insertSaleStmt->bind_param("dissss", $totalSale, $totalQuantity, $type, $customer_name, $customer_phone, $date);
            $insertSaleStmt->execute();
            
            // الحصول على معرف المبيعة
            $sale_id = $conn->insert_id;
            
            foreach ($selectedItems as $selectedItem) {
                $barcode = $selectedItem['barcode'];
                $quantity = (int)$selectedItem['quantity'];
                $price = (float)$selectedItem['price'];
                $total = $quantity * $price;

                // خصم الكمية
                $update = $conn->prepare("UPDATE items SET quantity = quantity - ? WHERE barcode = ?");
                $update->bind_param('is', $quantity, $barcode);
                $update->execute();
                $update->close();

                // الحصول على بيانات المنتج
                $itemStmt = $conn->prepare("SELECT name, retail_price, retail_price_two FROM items WHERE barcode = ?");
                $itemStmt->bind_param("s", $barcode);
                $itemStmt->execute();
                $itemResult = $itemStmt->get_result();
                $itemData = $itemResult->fetch_assoc();
                
                $product_name = $itemData['name'] ?? 'منتج غير معروف';
                $retail_price = $itemData['retail_price'] ?? $price;
                $retail_price_two = $itemData['retail_price_two'] ?? $price;

                // إدخال تفاصيل المنتج في sale_items
                $insertItemStmt = $conn->prepare("
                    INSERT INTO sale_items (
                        sale_id, barcode, name, quantity, price, retail_price, retail_price_two, sale_price
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                ");
                
                $insertItemStmt->bind_param("issidddd", $sale_id, $barcode, $product_name, $quantity, $price, $retail_price, $retail_price_two, $price);
                $insertItemStmt->execute();
                $insertItemStmt->close();
            }

            $conn->commit();
            header('Location: wholesale.php?success=1');
            exit;
            exit;

        } catch (Exception $e) {
            $conn->rollback();
            error_log('فشل تنفيذ البيع: ' . $e->getMessage());
            header('Location: wholesale.php?error=server');
            exit;
        }
    }

    // 🟧 حذف البيع
    else if ($_POST['action'] === 'delete') {
        $itemId = $_POST['sale_id'] ?? null; // هذا معرف من جدول sale_items

        if (!$itemId) {
            echo json_encode(['success' => false, 'message' => 'معرف البيع غير محدد']);
            exit;
        }

        $conn->begin_transaction();

        try {
            // جلب معرف البيع الرئيسي والمنتج من sale_items
            $getItemStmt = $conn->prepare("
                SELECT sale_id, barcode, quantity 
                FROM sale_items 
                WHERE id = ?
            ");
            $getItemStmt->bind_param('i', $itemId);
            $getItemStmt->execute();
            $itemResult = $getItemStmt->get_result();
            $itemData = $itemResult->fetch_assoc();
            $getItemStmt->close();

            if (!$itemData) {
                throw new Exception("العنصر غير موجود");
            }

            $saleId = $itemData['sale_id'];
            $barcode = $itemData['barcode'];
            $quantity = $itemData['quantity'];

            // إعادة الكمية للمخزون
            $updateStmt = $conn->prepare("UPDATE items SET quantity = quantity + ? WHERE barcode = ?");
            $updateStmt->bind_param('is', $quantity, $barcode);
            if (!$updateStmt->execute()) {
                throw new Exception("خطأ في إعادة الكمية للمخزون");
            }
            $updateStmt->close();

            // حذف العنصر من sale_items
            $deleteItemStmt = $conn->prepare("DELETE FROM sale_items WHERE id = ?");
            $deleteItemStmt->bind_param('i', $itemId);
            if (!$deleteItemStmt->execute()) {
                throw new Exception("خطأ في حذف العنصر");
            }
            $deleteItemStmt->close();

            // التحقق من وجود عناصر أخرى لنفس البيع
            $checkStmt = $conn->prepare("SELECT COUNT(*) as count FROM sale_items WHERE sale_id = ?");
            $checkStmt->bind_param('i', $saleId);
            $checkStmt->execute();
            $checkResult = $checkStmt->get_result();
            $checkData = $checkResult->fetch_assoc();
            $checkStmt->close();

            // إذا لم تعد هناك عناصر، احذف البيع الرئيسي
            if ($checkData['count'] == 0) {
                $deleteSaleStmt = $conn->prepare("DELETE FROM sales WHERE id = ?");
                $deleteSaleStmt->bind_param('i', $saleId);
                if (!$deleteSaleStmt->execute()) {
                    throw new Exception("خطأ في حذف السجل الرئيسي");
                }
                $deleteSaleStmt->close();
            } else {
                // إعادة حساب إجمالي البيع
                $recalcStmt = $conn->prepare("
                    UPDATE sales s SET 
                        total_price = (SELECT SUM(price * quantity) FROM sale_items WHERE sale_id = s.id),
                        quantity = (SELECT SUM(quantity) FROM sale_items WHERE sale_id = s.id)
                    WHERE s.id = ?
                ");
                $recalcStmt->bind_param('i', $saleId);
                $recalcStmt->execute();
                $recalcStmt->close();
            }

            $conn->commit();
            echo json_encode(['success' => true, 'message' => 'تم حذف العنصر وتحديث المخزون بنجاح']);

        } catch (Exception $e) {
            $conn->rollback();
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
        exit;
    }

    // 🟧 تعديل بيع بالجملة (متعدد العناصر)
    else if ($_POST['action'] === 'edit_bulk') {
        $mainSaleId = isset($_POST['sale_main_id']) ? intval($_POST['sale_main_id']) : 0;
        $customer_name = $_POST['customer_name'] ?? '';
        $customer_phone = $_POST['customer_phone'] ?? '';
        $itemsJson = $_POST['items'] ?? '[]';
        $items = json_decode($itemsJson, true);

        if ($mainSaleId <= 0 || !is_array($items) || empty($items)) {
            echo json_encode(['success' => false, 'message' => 'بيانات غير مكتملة']);
            exit;
        }

        $conn->begin_transaction();
        try {
            foreach ($items as $it) {
                $rowId = intval($it['id'] ?? 0);
                $newQty = intval($it['quantity'] ?? 0);
                if ($rowId <= 0 || $newQty <= 0) {
                    throw new Exception('بيانات عنصر غير صالحة');
                }
                // جلب بيانات العنصر الحالية
                $stmt = $conn->prepare("SELECT sale_id, barcode, quantity FROM sale_items WHERE id = ? AND sale_id = ?");
                $stmt->bind_param('ii', $rowId, $mainSaleId);
                $stmt->execute();
                $res = $stmt->get_result();
                $row = $res->fetch_assoc();
                $stmt->close();
                if (!$row) {
                    throw new Exception('العنصر المطلوب تعديله غير موجود');
                }
                $barcode = $row['barcode'];
                $oldQty = intval($row['quantity']);

                // إعادة الكمية القديمة للمخزون
                $restore = $conn->prepare("UPDATE items SET quantity = quantity + ? WHERE barcode = ?");
                $restore->bind_param('is', $oldQty, $barcode);
                if (!$restore->execute()) throw new Exception('خطأ في استرجاع الكمية');
                $restore->close();

                // تحقق من توفر الكمية الجديدة
                $check = $conn->prepare("SELECT quantity FROM items WHERE barcode = ?");
                $check->bind_param('s', $barcode);
                $check->execute();
                $stockRes = $check->get_result();
                $stockRow = $stockRes->fetch_assoc();
                $check->close();
                if (!$stockRow || intval($stockRow['quantity']) < $newQty) {
                    throw new Exception('الكمية المطلوبة غير متوفرة للباركود: ' . htmlspecialchars($barcode));
                }

                // خصم الكمية الجديدة
                $deduct = $conn->prepare("UPDATE items SET quantity = quantity - ? WHERE barcode = ?");
                $deduct->bind_param('is', $newQty, $barcode);
                if (!$deduct->execute()) throw new Exception('خطأ في خصم الكمية الجديدة');
                $deduct->close();

                // تحديث سطر البيع
                $upd = $conn->prepare("UPDATE sale_items SET quantity = ? WHERE id = ?");
                $upd->bind_param('ii', $newQty, $rowId);
                if (!$upd->execute()) throw new Exception('خطأ في تحديث بيانات العنصر');
                $upd->close();
            }

            // تحديث بيانات الزبون
            $updSale = $conn->prepare("UPDATE sales SET customer_name = ?, customer_phone = ? WHERE id = ?");
            $updSale->bind_param('ssi', $customer_name, $customer_phone, $mainSaleId);
            if (!$updSale->execute()) throw new Exception('خطأ في تحديث بيانات البيع');
            $updSale->close();

            // إعادة حساب الإجمالي والكمية
            $recalc = $conn->prepare("UPDATE sales s SET total_price = (SELECT SUM(price * quantity) FROM sale_items WHERE sale_id = s.id), quantity = (SELECT SUM(quantity) FROM sale_items WHERE sale_id = s.id) WHERE s.id = ?");
            $recalc->bind_param('i', $mainSaleId);
            if (!$recalc->execute()) throw new Exception('خطأ في إعادة حساب الإجمالي');
            $recalc->close();

            $conn->commit();
            echo json_encode(['success' => true, 'message' => 'تم حفظ التعديلات بنجاح']);
        } catch (Exception $e) {
            $conn->rollback();
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
        exit;
    }

    // 🟧 تعديل البيع
    else if ($_POST['action'] === 'edit') {
        $saleId = $_POST['sale_id'] ?? null;
        $newQuantity = (int)$_POST['quantity'];
        $customer_name = $_POST['customer_name'] ?? '';
        $customer_phone = $_POST['customer_phone'] ?? '';

        if (!$saleId || $newQuantity <= 0) {
            echo json_encode(['success' => false, 'message' => 'البيانات غير كاملة']);
            exit;
        }

        $conn->begin_transaction();

        try {
            // جلب بيانات العنصر من sale_items
            $itemStmt = $conn->prepare("
                SELECT si.sale_id, si.barcode, si.quantity, si.price 
                FROM sale_items si 
                WHERE si.id = ?
            ");
            $itemStmt->bind_param('i', $saleId);
            $itemStmt->execute();
            $itemResult = $itemStmt->get_result();
            $itemData = $itemResult->fetch_assoc();
            $itemStmt->close();

            if (!$itemData) {
                throw new Exception("العنصر غير موجود");
            }

            $mainSaleId = $itemData['sale_id'];
            $barcode = $itemData['barcode'];
            $oldQuantity = $itemData['quantity'];
            $price = $itemData['price'];

            // إعادة الكمية القديمة
            $restoreStmt = $conn->prepare("UPDATE items SET quantity = quantity + ? WHERE barcode = ?");
            $restoreStmt->bind_param('is', $oldQuantity, $barcode);
            if (!$restoreStmt->execute()) {
                throw new Exception("خطأ في إعادة الكمية القديمة");
            }
            $restoreStmt->close();

            // تحقق من توفر الكمية الجديدة
            $checkStmt = $conn->prepare("SELECT quantity FROM items WHERE barcode = ?");
            $checkStmt->bind_param('s', $barcode);
            $checkStmt->execute();
            $checkResult = $checkStmt->get_result();
            $itemStock = $checkResult->fetch_assoc();
            $checkStmt->close();

            if (!$itemStock || $itemStock['quantity'] < $newQuantity) {
                throw new Exception("الكمية المطلوبة غير متوفرة. المتاحة: " . ($itemStock['quantity'] ?? 0));
            }

            // خصم الكمية الجديدة
            $deductStmt = $conn->prepare("UPDATE items SET quantity = quantity - ? WHERE barcode = ?");
            $deductStmt->bind_param('is', $newQuantity, $barcode);
            if (!$deductStmt->execute()) {
                throw new Exception("خطأ في خصم الكمية الجديدة");
            }
            $deductStmt->close();

            // تحديث عنصر البيع
            $updateItemStmt = $conn->prepare("UPDATE sale_items SET quantity = ? WHERE id = ?");
            $updateItemStmt->bind_param('ii', $newQuantity, $saleId);
            if (!$updateItemStmt->execute()) {
                throw new Exception("خطأ في تحديث بيانات العنصر");
            }
            $updateItemStmt->close();

            // تحديث بيانات البيع الرئيسي
            $updateSaleStmt = $conn->prepare("UPDATE sales SET customer_name = ?, customer_phone = ? WHERE id = ?");
            $updateSaleStmt->bind_param('ssi', $customer_name, $customer_phone, $mainSaleId);
            if (!$updateSaleStmt->execute()) {
                throw new Exception("خطأ في تحديث بيانات البيع");
            }
            $updateSaleStmt->close();

            // إعادة حساب إجمالي البيع
            $recalcStmt = $conn->prepare("
                UPDATE sales s SET 
                    total_price = (SELECT SUM(price * quantity) FROM sale_items WHERE sale_id = s.id),
                    quantity = (SELECT SUM(quantity) FROM sale_items WHERE sale_id = s.id)
                WHERE s.id = ?
            ");
            $recalcStmt->bind_param('i', $mainSaleId);
            if (!$recalcStmt->execute()) {
                throw new Exception("خطأ في إعادة حساب الإجمالي");
            }
            $recalcStmt->close();

            $conn->commit();
            echo json_encode(['success' => true, 'message' => 'تم تعديل البيع بنجاح']);

        } catch (Exception $e) {
            $conn->rollback();
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
        exit;
    }
}

$result = $conn->query("SELECT * FROM items");
$items = [];
while ($row = $result->fetch_assoc()) {
    $items[] = $row;
}

?>

<!DOCTYPE html>
<html dir="rtl" lang="ar">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>مبيعات الجملة</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link rel="stylesheet" href="../assets/css/style.css">



</head>
<body>
    <div class="container-fluid mt-4 px-4">
        <div class="d-flex justify-content-between align-items-center mb-4">
            <div class="d-flex align-items-center gap-3">
                <a href="../index.php" class="btn btn-outline-primary">
                    <i class="fas fa-arrow-right me-2"></i>عودة
                </a>
                <h1 class="h3 mb-0"><i class="fas fa-boxes me-2"></i>مبيعات الجملة</h1>
            </div>
        </div>

        <!-- حقل قراءة الباركود -->
        <div class="card mb-4">
            <div class="card-body">
                <div class="row">
                    <div class="col-md-6">
                        <div class="input-group">
                            <span class="input-group-text"><i class="fas fa-barcode"></i></span>
                            <input type="text" id="barcodeInput" class="form-control" 
                                   placeholder="امسح الباركود أو اكتبه هنا..." 
                                   autofocus>
                            <input type="number" id="quickQuantity" class="form-control" 
                                   value="1" min="1" style="max-width: 100px"
                                   placeholder="الكمية">
                        </div>
                    </div>
                </div>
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
                    </div>
                    <div class="card-body">
                        <div class="row row-cols-1 row-cols-md-2 row-cols-lg-3 g-4" id="productsGrid">
                            <?php foreach ($items as $item): ?>
                            <?php if ($item['quantity'] > 0): ?>
                            <div class="col">
                                <div class="card h-100 product-card" data-product-id="<?php echo htmlspecialchars($item['barcode']); ?>">
                                    <div class="card-body">
                                        <h5 class="card-title"><?php echo htmlspecialchars($item['name']); ?></h5>
                                        <div class="product-details">
                                            <p class="mb-1"><i class="fas fa-barcode me-2"></i><?php echo htmlspecialchars($item['barcode']); ?></p>
                                            <p class="mb-1"><i class="fas fa-boxes me-2"></i>الكمية: <?php echo htmlspecialchars($item['quantity']); ?></p>
                                            <p class="mb-3"><i class="fas fa-tag me-2"></i>السعر: <?php echo htmlspecialchars($item['wholesale_sale_price']); ?> د.ع</p>
                                            <div class="d-flex align-items-center">
                                                <div class="flex-grow-1 me-2">
                                                    <input type="number" class="form-control form-control-sm product-quantity" 
                                                           min="1" max="<?php echo htmlspecialchars($item['quantity']); ?>" value="1">
                                                </div>
                                                <button class="btn btn-primary btn-sm" 
                                                        onclick="selectProduct('<?php echo $item['barcode']; ?>', 
                                                                               '<?php echo htmlspecialchars($item['name']); ?>', 
                                                                               <?php echo $item['wholesale_sale_price']; ?>, 
                                                                               <?php echo $item['quantity']; ?>)">
                                                    <i class="fas fa-plus me-1"></i>
                                                    اختيار
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <?php endif; ?>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-md-4">
                <!-- نموذج البيع بالجملة -->
                <div class="card">
                    <div class="card-header">
                        <h5 class="card-title mb-0"><i class="fas fa-shopping-cart me-2"></i>بيع بالجملة</h5>
                    </div>
                    <div class="card-body">
                        <form id="wholesaleForm" method="POST">
                            <input type="hidden" name="action" value="wholesale_sale">
                            <input type="hidden" name="itemsData" id="itemsData">
                            
                            <div class="mb-3">
                                <label for="customerName" class="form-label">اسم الزبون</label>
                                <input type="text" class="form-control" id="customerName" name="customer_name" required>
                            </div>
                            
                            <div class="mb-3">
                                <label for="customerPhone" class="form-label">رقم الهاتف</label>
                                <input type="text" class="form-control" id="customerPhone" name="customer_phone" required>
                            </div>
                            
                            <div class="mb-3">
                                <label class="form-label">المنتجات المحددة</label>
                                <div id="selectedItems" class="list-group mb-3">
                                    <!-- سيتم إضافة المنتجات هنا -->
                                </div>
                            </div>
                            
                            <div class="mb-4">
                                <div class="d-flex justify-content-between align-items-center mb-2">
                                    <span class="h5 mb-0">المجموع الكلي:</span>
                                    <span class="h5 mb-0" id="totalAmount">0 د.ع</span>
                                </div>
                            </div>
                            
                            <button type="submit" class="btn btn-success w-100" id="submitSale">
                                <i class="fas fa-check me-1"></i> تأكيد البيع
                            </button>
                        </form>
                    </div>
                </div>
            </div>
        </div>

        <!-- جدول التقرير -->
        <div class="card mt-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h5 class="card-title mb-0"><i class="fas fa-file-alt me-2"></i>تقرير المبيعات بالجملة</h5>
                <button class="btn btn-outline-primary btn-sm" onclick="printReport()">
                    <i class="fas fa-print me-1"></i>طباعة
                </button>
            </div>
            <div class="card-body">
                <div class="table-responsive">
                    <table class="table table-striped table-hover" id="salesReport">
                        <thead>
                            <tr>
                                <th>اسم المنتج</th>
                                <th>الباركود</th>
                                <th>الزبون</th>
                                <th>رقم الهاتف</th>
                                <th>الكمية</th>
                                <th>الإجمالي</th>
                                <th>الإجراءات</th>
                            </tr>
                        </thead>
                        <tbody>
<?php
date_default_timezone_set('Asia/Baghdad');


// جلب جميع الطلبات من جدول sales من نوع wholesale
$salesQuery = $conn->query("SELECT * FROM sales WHERE type = 'wholesale' ORDER BY date DESC");
$wholesaleSales = [];
$totalSales = 0;

if ($salesQuery && $salesQuery->num_rows > 0) {
    while ($sale = $salesQuery->fetch_assoc()) {
        // جلب المنتجات المرتبطة بالطلب
        $itemsResult = $conn->query("SELECT id, name, quantity, price, barcode FROM sale_items WHERE sale_id = " . intval($sale['id']));
        $products = [];
        $productsBarcodes = [];
        $productsQty = 0;
        $productsTotal = 0;
        $itemsDetails = [];
        while ($item = $itemsResult->fetch_assoc()) {
            $products[] = htmlspecialchars($item['name']) . ' (' . intval($item['quantity']) . ')';
            $productsBarcodes[] = htmlspecialchars($item['barcode']);
            $productsQty += intval($item['quantity']);
            $productsTotal += floatval($item['price']) * intval($item['quantity']);
            $itemsDetails[] = [
                'id' => (int)$item['id'],
                'name' => $item['name'],
                'barcode' => $item['barcode'],
                'quantity' => (int)$item['quantity'],
                'price' => (float)$item['price']
            ];
        }
        $sale['products'] = implode('، ', $products);
        $sale['barcodes'] = implode('، ', $productsBarcodes);
        $sale['productsQty'] = $productsQty;
        $sale['productsTotal'] = $productsTotal;
        $sale['itemsDetails'] = $itemsDetails;
        $wholesaleSales[] = $sale;
        $totalSales += $productsTotal;
    }
}
?>

<?php foreach ($wholesaleSales as $sale): ?>
    <?php foreach ($sale['itemsDetails'] as $item): ?>
    <tr data-date="<?= date('Y-m-d', strtotime($sale['date'])) ?>" data-total="<?= $sale['total_price'] ?>">
        <td><?= htmlspecialchars($item['name']) ?> (<?= $item['quantity'] ?>)</td>
        <td><?= htmlspecialchars($item['barcode']) ?></td>
        <td><?= htmlspecialchars($sale['customer_name'] ?? '') ?></td>
        <td><?= htmlspecialchars($sale['customer_phone'] ?? '') ?></td>
        <td><?= $item['quantity'] ?></td>
        <td><?= number_format($item['price'] * $item['quantity']) ?> د.ع</td>
        <td>
            <div class="btn-group btn-group-sm">
                <button type="button" class="btn btn-info" onclick="viewSale('<?= htmlspecialchars(json_encode($sale)) ?>')">
                    <i class="fas fa-eye"></i>
                </button>
                <button type="button" class="btn btn-warning" onclick="editSale('<?= htmlspecialchars(json_encode($sale, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>')">
                    <i class="fas fa-edit"></i>
                </button>
                <button class="btn btn-sm btn-danger" onclick="showDeleteConfirmation('<?= $item['id'] ?>', '<?= htmlspecialchars($item['name']) ?>')">
                    <i class="fas fa-trash"></i>
                </button>
            </div>
        </td>
    </tr>
    <?php endforeach; ?>
<?php endforeach; ?>

                        </tbody>
                        <tfoot>
                            <tr class="table-primary fw-bold">
                                <td colspan="6" class="text-end">إجمالي المبيعات:</td>
                                <td><?php echo number_format($totalSales); ?> د.ع</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        </div>


    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
    <style>
        .toast {
            position: fixed;
            top: 20px;
            right: 20px;
            z-index: 9999;
        }
        /* أشكال المنبثقات */
        .modal-rect .modal-content { border-radius: 0; }
        .modal-rect .modal-dialog { max-width: 860px; }
        /* نمط مربع اختياري */
        .modal-square .modal-content { border-radius: 0; height: 600px; }
        .modal-square .modal-dialog { width: 600px; max-width: 95vw; }
        @media (max-width: 768px) {
            .modal-square .modal-content { height: 80vh; }
            .modal-square .modal-dialog { width: 90vw; }
        }
    </style>
    <script>
        let selectedProducts = [];
        let lastBarcodeScan = '';
        let barcodeBuffer = '';
        let barcodeTimeout;

        // معالجة قراءة الباركود
        document.getElementById('barcodeInput').addEventListener('input', function(e) {
            clearTimeout(barcodeTimeout);
            barcodeBuffer = e.target.value;
            
            barcodeTimeout = setTimeout(() => {
                if (barcodeBuffer) {
                    processBarcode(barcodeBuffer);
                    e.target.value = '';
                    barcodeBuffer = '';
                }
            }, 150); // انتظار 150 ملي ثانية للتأكد من اكتمال المسح
        });

        function processBarcode(barcode) {
            const quantity = parseInt(document.getElementById('quickQuantity').value) || 1;
            const productCard = document.querySelector(`[data-product-id="${barcode}"]`);
            
            if (!productCard) {
                alert('لم يتم العثور على المنتج');
                return;
            }

            const name = productCard.querySelector('.card-title').textContent;
            const priceText = productCard.querySelector('.product-details p:nth-child(3)').textContent;
            const price = parseFloat(priceText.match(/\d+/)[0]);
            const maxQuantity = parseInt(productCard.querySelector('.product-quantity').getAttribute('max'));

            if (quantity <= 0 || quantity > maxQuantity) {
                alert('الكمية غير صحيحة');
                return;
            }

            // إضافة المنتج إلى السلة
            const existingProductIndex = selectedProducts.findIndex(p => p.barcode === barcode);
            
            if (existingProductIndex !== -1) {
                const newQuantity = selectedProducts[existingProductIndex].quantity + quantity;
                if (newQuantity > maxQuantity) {
                    alert('لا يمكن تجاوز الكمية المتوفرة');
                    return;
                }
                selectedProducts[existingProductIndex].quantity = newQuantity;
            } else {
                selectedProducts.push({
                    barcode,
                    name,
                    price,
                    quantity,
                    maxQuantity
                });
            }

            updateSelectedItemsList();
            updateTotalAmount();

            // تأثير بصري لتأكيد الإضافة
            productCard.classList.add('selected-item');
            setTimeout(() => {
                productCard.classList.remove('selected-item');
            }, 500);
        }

        function selectProduct(barcode, name, price, maxQuantity) {
            const productCard = document.querySelector(`[data-product-id="${barcode}"]`);
            const quantityInput = productCard.querySelector('.product-quantity');
            const quantity = parseInt(quantityInput.value);

            if (quantity <= 0 || quantity > maxQuantity) {
                alert('الكمية غير صحيحة');
                return;
            }

            // التحقق من وجود المنتج مسبقاً
            const existingProductIndex = selectedProducts.findIndex(p => p.barcode === barcode);
            
            if (existingProductIndex !== -1) {
                const newQuantity = selectedProducts[existingProductIndex].quantity + quantity;
                if (newQuantity > maxQuantity) {
                    alert('لا يمكن تجاوز الكمية المتوفرة');
                    return;
                }
                selectedProducts[existingProductIndex].quantity = newQuantity;
            } else {
                selectedProducts.push({
                    barcode,
                    name,
                    price,
                    quantity,
                    maxQuantity
                });
            }

            updateSelectedItemsList();
            updateTotalAmount();
            quantityInput.value = 1;
        }

        function removeProduct(index) {
            selectedProducts.splice(index, 1);
            updateSelectedItemsList();
            updateTotalAmount();
        }

        function updateQuantity(index, newQuantity) {
            if (newQuantity <= 0 || newQuantity > selectedProducts[index].maxQuantity) {
                alert('الكمية غير صحيحة');
                updateSelectedItemsList();
                return;
            }
            selectedProducts[index].quantity = newQuantity;
            updateTotalAmount();
        }

        function updateSelectedItemsList() {
            const container = document.getElementById('selectedItems');
            container.innerHTML = '';

            selectedProducts.forEach((product, index) => {
                const item = document.createElement('div');
                item.className = 'list-group-item';
                item.innerHTML = `
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <h6 class="mb-1">${product.name}</h6>
                            <small class="text-muted">السعر: ${product.price} د.ع</small>
                        </div>
                        <div class="d-flex align-items-center">
                            <input type="number" class="form-control form-control-sm me-2" 
                                   style="width: 70px" value="${product.quantity}" 
                                   min="1" max="${product.maxQuantity}"
                                   onchange="updateQuantity(${index}, parseInt(this.value))">
                            <button class="btn btn-danger btn-sm" onclick="removeProduct(${index})">
                                <i class="fas fa-times"></i>
                            </button>
                        </div>
                    </div>
                `;
                container.appendChild(item);
            });

            // تحديث البيانات المخفية
            document.getElementById('itemsData').value = JSON.stringify(selectedProducts);
        }

        function updateTotalAmount() {
            const total = selectedProducts.reduce((sum, product) => {
                return sum + (product.price * product.quantity);
            }, 0);
            document.getElementById('totalAmount').textContent = `${total} د.ع`;
        }

        function searchProducts() {
            const searchText = document.getElementById('productSearch').value.toLowerCase();
            const cards = document.querySelectorAll('.product-card');

            cards.forEach(card => {
                const name = card.querySelector('.card-title').textContent.toLowerCase();
                const barcode = card.getAttribute('data-product-id').toLowerCase();
                card.closest('.col').style.display = 
                    name.includes(searchText) || barcode.includes(searchText) ? '' : 'none';
            });
        }

        // التحقق من النموذج قبل الإرسال
        document.getElementById('wholesaleForm').addEventListener('submit', function(e) {
            document.getElementById('itemsData').value = JSON.stringify(selectedProducts);
            console.log('selectedProducts:', selectedProducts);
            console.log('itemsData:', document.getElementById('itemsData').value);
            if (selectedProducts.length === 0) {
                e.preventDefault();
                alert('الرجاء اختيار منتج واحد على الأقل');
            }
        });

        function showDeleteConfirmation(saleId, customerName) {
            const modalContent = `
                <div class="modal fade" id="deleteConfirmModal" tabindex="-1" aria-hidden="true">
                    <div class="modal-dialog modal-dialog-centered">
                        <div class="modal-content">
                            <div class="modal-header">
                                <h5 class="modal-title">تأكيد الحذف</h5>
                                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                            </div>
                            <div class="modal-body">
                                <p class="text-center">هل أنت متأكد من حذف بيع الزبون ${customerName}؟</p>
                            </div>
                            <div class="modal-footer">
                                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إلغاء</button>
                                <button type="button" class="btn btn-danger" onclick="confirmDelete('${saleId}')">حذف</button>
                            </div>
                        </div>
                    </div>
                </div>`;

            // إزالة المودال السابق إن وجد
            const existingModal = document.getElementById('deleteConfirmModal');
            if (existingModal) {
                existingModal.remove();
            }

            // إضافة المودال الجديد وعرضه
            document.body.insertAdjacentHTML('beforeend', modalContent);
            const modal = new bootstrap.Modal(document.getElementById('deleteConfirmModal'));
            modal.show();
        }

        async function confirmDelete(saleId) {
            const modal = bootstrap.Modal.getInstance(document.getElementById('deleteConfirmModal'));
            modal.hide();


            try {
                const formData = new FormData();
                formData.append('action', 'delete');
                formData.append('sale_id', saleId);

                const response = await fetch('wholesale.php', {
                    method: 'POST',
                    body: formData,
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest'
                    }
                });

                if (!response.ok) {
                    throw new Error('حدث خطأ في الاتصال بالخادم');
                }

                const result = await response.json();
                
                if (result.success) {
                    showSuccessMessage(result.message);
                    setTimeout(() => location.reload(), 1500);
                } else {
                    showErrorMessage(result.message || 'حدث خطأ أثناء الحذف');
                }
            } catch (error) {
                console.error('Error:', error);
                showErrorMessage(error.message || 'حدث خطأ أثناء الحذف');
            }
        }

        // تهيئة المتغيرات عند تحميل الصفحة
        document.addEventListener('DOMContentLoaded', function() {
            updateTotalAmount();
        });

        // دالة معاينة البيع
        function viewSale(saleData) {
            const sale = JSON.parse(saleData);
            let productsTable = '';
            if (sale.itemsDetails && Array.isArray(sale.itemsDetails) && sale.itemsDetails.length > 0) {
                productsTable = `<table class='table table-bordered table-striped mb-0'><thead class='table-info'><tr><th>اسم المنتج</th><th>الكمية</th><th>السعر</th></tr></thead><tbody>`;
                sale.itemsDetails.forEach(item => {
                    productsTable += `<tr><td>${item.name}</td><td>${item.quantity}</td><td>${parseFloat(item.price).toLocaleString()} د.ع</td></tr>`;
                });
                productsTable += `</tbody></table>`;
            } else {
                productsTable = `<div><strong>المنتجات:</strong> ${sale.products}</div>`;
            }
            const modalContent = `
                <div class="modal fade" id="viewSaleModal" tabindex="-1">
                    <div class="modal-dialog modal-rect">
                        <div class="modal-content">
                            <div class="modal-header bg-info text-white">
                                <h5 class="modal-title">تفاصيل البيع</h5>
                                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                            </div>
                            <div class="modal-body">
                                <div class="card mb-3">
                                    <div class="card-header bg-light">
                                        <h6 class="mb-0">تفاصيل المنتجات</h6>
                                    </div>
                                    <div class="card-body">
                                        ${productsTable}
                                    </div>
                                </div>
                                <div class="card mb-3">
                                    <div class="card-header bg-light">
                                        <h6 class="mb-0">بيانات الزبون</h6>
                                    </div>
                                    <div class="card-body">
                                        <p><strong>الزبون:</strong> ${sale.customer_name}</p>
                                        <p><strong>رقم الهاتف:</strong> ${sale.customer_phone}</p>
                                    </div>
                                </div>
                                <div class="card">
                                    <div class="card-header bg-light">
                                        <h6 class="mb-0">تفاصيل البيع</h6>
                                    </div>
                                    <div class="card-body">
                                        <p><strong>الإجمالي:</strong> ${parseFloat(sale.productsTotal).toLocaleString()} د.ع</p>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>`;
            // إزالة المودال السابق إن وجد
            const existingModal = document.getElementById('viewSaleModal');
            if (existingModal) {
                existingModal.remove();
            }
            // إضافة المودال الجديد وعرضه
            document.body.insertAdjacentHTML('beforeend', modalContent);
            const modal = new bootstrap.Modal(document.getElementById('viewSaleModal'));
            modal.show();
        }

        // دالة تعديل البيع
        function editSale(saleData) {
            const sale = JSON.parse(saleData);
            let productsTable = '';
            if (sale.itemsDetails && Array.isArray(sale.itemsDetails) && sale.itemsDetails.length > 0) {
                productsTable = `
                    <div class='table-responsive'>
                        <table class='table table-bordered table-striped mb-0'>
                            <thead class='table-primary'>
                                <tr>
                                    <th>الباركود</th>
                                    <th>اسم المنتج</th>
                                    <th style="width:120px">الكمية</th>
                                    <th>السعر</th>
                                    <th>المجموع</th>
                                </tr>
                            </thead>
                            <tbody>
                                ${sale.itemsDetails.map(it => `
                                    <tr class="edit-item-row" data-id="${it.id}" data-price="${it.price}">
                                        <td><span class="text-muted">${it.barcode || ''}</span></td>
                                        <td>${it.name}</td>
                                        <td>
                                            <input type="number" class="form-control form-control-sm edit-qty-input" min="1" value="${it.quantity}" oninput="this.value = Math.max(1, parseInt(this.value||1))">
                                        </td>
                                        <td>${parseFloat(it.price).toLocaleString()} د.ع</td>
                                        <td class="row-total">${(parseFloat(it.price) * parseInt(it.quantity)).toLocaleString()} د.ع</td>
                                    </tr>
                                `).join('')}
                            </tbody>
                        </table>
                    </div>
                `;
            } else {
                productsTable = `<div><strong>المنتجات:</strong> ${sale.products}</div>`;
            }
            const modalContent = `
                <div class="modal fade" id="editSaleModal" tabindex="-1">
                    <div class="modal-dialog modal-xl modal-rect" style="max-width:1200px;">
                        <div class="modal-content">
                            <div class="modal-header bg-primary text-white">
                                <h5 class="modal-title">تعديل البيع</h5>
                                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                            </div>
                            <div class="modal-body">
                                <form id="editSaleForm">
                                    <input type="hidden" name="action" value="edit_bulk">
                                    <input type="hidden" name="sale_main_id" value="${sale.id}">
                                    <div class="d-flex mb-4 gap-3 flex-row align-items-stretch justify-content-center" style="min-height:220px;">
                                        <div class="card flex-fill text-center" style="min-width:320px;max-width:400px;display:flex;flex-direction:column;justify-content:stretch;">
                                            <div class="card-header bg-light">
                                                <h6 class="mb-0">تفاصيل المنتجات</h6>
                                            </div>
                                            <div class="card-body d-flex align-items-center justify-content-center" style="flex:1;">
                                                ${productsTable}
                                            </div>
                                        </div>
                                        <div class="card flex-fill text-center" style="min-width:220px;max-width:300px;display:flex;flex-direction:column;justify-content:stretch;">
                                            <div class="card-header bg-light">
                                                <h6 class="mb-0">بيانات الزبون</h6>
                                            </div>
                                            <div class="card-body d-flex flex-column align-items-center justify-content-center" style="flex:1;">
                                                <div class="mb-3 w-100">
                                                    <label class="form-label">اسم الزبون</label>
                                                    <input type="text" class="form-control text-center" name="customer_name" value="${sale.customer_name}" required>
                                                </div>
                                                <div class="mb-3 w-100">
                                                    <label class="form-label">رقم الهاتف</label>
                                                    <input type="text" class="form-control text-center" name="customer_phone" value="${sale.customer_phone}" required>
                                                </div>
                                            </div>
                                        </div>
                                        <div class="card flex-fill text-center" style="min-width:220px;max-width:300px;display:flex;flex-direction:column;justify-content:stretch;">
                                            <div class="card-header bg-light">
                                                <h6 class="mb-0">تفاصيل البيع</h6>
                                            </div>
                                            <div class="card-body d-flex flex-column align-items-center justify-content-center" style="flex:1;">
                                                <div class="mb-3 w-100">
                                                    <label class="form-label">الإجمالي</label>
                                                    <input type="text" id="editGrandTotal" class="form-control text-center" value="${parseFloat(sale.productsTotal).toLocaleString()} د.ع" readonly>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                    <div id="editError" class="alert alert-danger d-none"></div>
                                    <div class="text-end">
                                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إلغاء</button>
                                        <button type="submit" class="btn btn-primary">حفظ التعديلات</button>
                                    </div>
                                </form>
                            </div>
                        </div>
                    </div>
                </div>`;
            // إضافة المودال الجديد وعرضه
            document.body.insertAdjacentHTML('beforeend', modalContent);
            const modal = new bootstrap.Modal(document.getElementById('editSaleModal'));
            modal.show();
            // تحديث الإجمالي المباشر عند تغيير الكميات
            const tbl = document.querySelector('#editSaleModal .table');
            if (tbl) {
                tbl.addEventListener('input', function(e){
                    if (!e.target.classList.contains('edit-qty-input')) return;
                    const row = e.target.closest('.edit-item-row');
                    if (!row) return;
                    const price = parseFloat(row.getAttribute('data-price')) || 0;
                    const qty = parseInt(e.target.value) || 1;
                    row.querySelector('.row-total').textContent = (price * qty).toLocaleString() + ' د.ع';
                    // recalc grand total
                    let grand = 0;
                    document.querySelectorAll('#editSaleModal .edit-item-row').forEach(r => {
                        const p = parseFloat(r.getAttribute('data-price')) || 0;
                        const q = parseInt(r.querySelector('.edit-qty-input').value) || 1;
                        grand += p * q;
                    });
                    const gEl = document.getElementById('editGrandTotal');
                    if (gEl) gEl.value = grand.toLocaleString() + ' د.ع';
                });
            }

            // معالجة تقديم نموذج التعديل
            document.getElementById('editSaleForm').addEventListener('submit', async function(e) {
                e.preventDefault();
                const formData = new FormData(this);
                // تجميع العناصر المعدلة
                const items = [];
                document.querySelectorAll('#editSaleModal .edit-item-row').forEach(row => {
                    const id = parseInt(row.getAttribute('data-id'));
                    const qty = parseInt(row.querySelector('.edit-qty-input').value) || 1;
                    items.push({ id: id, quantity: qty });
                });
                formData.set('items', JSON.stringify(items));
                const errorDiv = document.getElementById('editError');
                try {
                    const response = await fetch('wholesale.php', {
                        method: 'POST',
                        body: formData
                    });
                    const result = await response.json();
                    if (result.success) {
                        modal.hide();
                        location.reload();
                    } else {
                        errorDiv.textContent = result.message || 'حدث خطأ أثناء تحديث البيع';
                        errorDiv.classList.remove('d-none');
                    }
                } catch (error) {
                    errorDiv.textContent = 'حدث خطأ أثناء الحفظ';
                    errorDiv.classList.remove('d-none');
                }
            });
        }

        // دالة حذف البيع
        function deleteSale(saleId) {
            if (confirm('هل أنت متأكد من حذف هذا البيع؟')) {
                // هنا يمكن إضافة كود AJAX لحذف البيع
                alert('تم حذف البيع');
                location.reload();
            }
        }

        function showSuccessMessage(message) {
            const toastContent = `
                <div class="toast align-items-center text-white bg-success border-0" role="alert" aria-live="assertive" aria-atomic="true">
                    <div class="d-flex">
                        <div class="toast-body">
                            ${message}
                        </div>
                        <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast"></button>
                    </div>
                </div>`;
            showToast(toastContent);
        }

        function showErrorMessage(message) {
            const toastContent = `
                <div class="toast align-items-center text-white bg-danger border-0" role="alert" aria-live="assertive" aria-atomic="true">
                    <div class="d-flex">
                        <div class="toast-body">
                            ${message}
                        </div>
                        <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast"></button>
                    </div>
                </div>`;
            showToast(toastContent);
        }

        function showToast(content) {
            // إزالة التنبيه السابق إن وجد
            const existingToast = document.querySelector('.toast');
            if (existingToast) {
                existingToast.remove();
            }

            // إضافة التنبيه الجديد
            document.body.insertAdjacentHTML('beforeend', content);
            const toastElement = document.querySelector('.toast');
            const toast = new bootstrap.Toast(toastElement, { delay: 3000 });
            toast.show();
        }

        function printReport() {
            const printContent = document.getElementById('salesReport').outerHTML;
            const printWindow = window.open('', '', 'height=600,width=800');
            
            printWindow.document.write(`
                <html dir="rtl">
                <head>
                    <title>تقرير المبيعات بالجملة</title>
                    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
                    <style>
                        @media print {
                            .table { border-collapse: collapse !important; }
                            .table td, .table th { background-color: #fff !important; }
                        }
                    </style>
                </head>
                <body class="p-4">
                    <h3 class="mb-4 text-center">تقرير المبيعات بالجملة</h3>
                    ${printContent}
                </body>
                </html>
            `);
            
            printWindow.document.close();
            printWindow.focus();
            setTimeout(() => {
                printWindow.print();
                printWindow.close();
            }, 250);
        }
    </script>
</body>
</html>
