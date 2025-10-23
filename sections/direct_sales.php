<?php
require_once '../includes/config.php';
require_once '../includes/db.php';
session_start();

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// التحقق من تسجيل الدخول
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'direct_sales') {
    header('Location: ../index.php');
    exit;
}

$conn = dbConnect();

// جلب العناصر من قاعدة البيانات لعرضها في الواجهة
$items = [];
$result = $conn->query("SELECT * FROM items");
while ($row = $result->fetch_assoc()) {
    $items[] = $row; // مصفوفة متعددة الصفوف تستخدم في واجهة HTML
}

// معالجة البيع المباشر
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'make_sale') {
    $selectedItems = json_decode($_POST['itemsData'], true);

    if (!empty($selectedItems)) {
        // إعادة بناء المنتجات كمصفوفة مرجعية حسب الباركود
        $itemsByBarcode = [];
        $result = $conn->query("SELECT * FROM items");
        while ($row = $result->fetch_assoc()) {
            $itemsByBarcode[$row['barcode']] = $row;
        }

        $success = true;

        // التحقق من الكمية المتوفرة
        foreach ($selectedItems as $item) {
            $barcode = $item['barcode'];
            $requestedQty = $item['quantity'];

            if (!isset($itemsByBarcode[$barcode]) || $itemsByBarcode[$barcode]['quantity'] < $requestedQty) {
                $success = false;
                break;
            }
        }

        if ($success) {
            $conn->begin_transaction();
            try {
                // إنشاء مبيعة جديدة (سجل رئيسي)
                $date = date('Y-m-d H:i:s');
                $type = 'direct';
                $totalSale = 0;
                $totalQuantity = 0;
                
                // حساب المجموع الكلي
                foreach ($selectedItems as $item) {
                    $totalSale += $item['quantity'] * $item['price'];
                    $totalQuantity += $item['quantity'];
                }
                
                // إدخال السجل الرئيسي للمبيعة مع جميع الحقول المطلوبة للتقارير
                $insertSaleStmt = $conn->prepare("
                    INSERT INTO sales (
                        total_price, quantity, type, date, status, delivery_area, delivery_fee, customer_name, customer_phone, notes, is_return
                    ) VALUES (?, ?, ?, ?, 'completed', 'baghdad', 0, NULL, NULL, 'مبيعة مباشرة', 0)
                ");
                
                if ($insertSaleStmt === false) {
                    throw new Exception("خطأ في التحضير: " . $conn->error);
                }
                
                $insertSaleStmt->bind_param("diss", $totalSale, $totalQuantity, $type, $date);
                if (!$insertSaleStmt->execute()) {
                    throw new Exception("خطأ في تنفيذ إدخال المبيعة: " . $insertSaleStmt->error);
                }
                $insertSaleStmt->close();
                
                // الحصول على معرف المبيعة
                $sale_id = $conn->insert_id;
                
                foreach ($selectedItems as $item) {
                    $barcode = $item['barcode'];
                    $quantity = $item['quantity'];
                    $price = $item['price'];
                    $total = $quantity * $price;

                    // تحديث المخزون
                    $updateStmt = $conn->prepare("UPDATE items SET quantity = quantity - ? WHERE barcode = ?");
                    $updateStmt->bind_param("is", $quantity, $barcode);
                    if (!$updateStmt->execute()) {
                        throw new Exception("خطأ في تحديث المخزون: " . $updateStmt->error);
                    }
                    $updateStmt->close();

                    // الحصول على بيانات المنتج
                    $itemStmt = $conn->prepare("SELECT name, retail_price, retail_price_two FROM items WHERE barcode = ?");
                    $itemStmt->bind_param("s", $barcode);
                    $itemStmt->execute();
                    $itemResult = $itemStmt->get_result();
                    $itemData = $itemResult->fetch_assoc();
                    $itemStmt->close();
                    
                    $product_name = $itemData['name'] ?? 'منتج غير معروف';
                    $retail_price = $itemData['retail_price'] ?? $price;
                    $retail_price_two = $itemData['retail_price_two'] ?? $price;

                    // إدخال تفاصيل المنتج في sale_items
                    $insertItemStmt = $conn->prepare("
                        INSERT INTO sale_items (
                            sale_id, barcode, name, quantity, price, retail_price, retail_price_two, sale_price
                        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                    ");
                    
                    if ($insertItemStmt === false) {
                        throw new Exception("خطأ في التحضير: " . $conn->error);
                    }
                    
                    $insertItemStmt->bind_param("issidddd", $sale_id, $barcode, $product_name, $quantity, $price, $retail_price, $retail_price_two, $price);
                    
                    if (!$insertItemStmt->execute()) {
                        throw new Exception("خطأ في تنفيذ إدخال المنتج: " . $insertItemStmt->error);
                    }
                    $insertItemStmt->close();
                }
                
                // تحديث حالة المبيعة إلى "مكتمل" بعد إضافة جميع المنتجات
                $updateStatusStmt = $conn->prepare("UPDATE sales SET status = 'completed' WHERE id = ?");
                $updateStatusStmt->bind_param("i", $sale_id);
                $updateStatusStmt->execute();
                $updateStatusStmt->close();
                
                $conn->commit();
                header('Location: direct_sales.php?success=1');
                exit;
            } catch (Exception $e) {
                $conn->rollback();
                error_log("خطأ في البيع المباشر: " . $e->getMessage());
                // إضافة تفاصيل أكثر للخطأ
                $errorDetails = "خطأ: " . $e->getMessage() . " | الملف: " . $e->getFile() . " | السطر: " . $e->getLine();
                header('Location: direct_sales.php?error=database&msg=' . urlencode($errorDetails));
                exit;
            }
            exit;
        } else {
            header('Location: direct_sales.php?error=quantity');
            exit;
        }
    } else {
        header('Location: direct_sales.php?error=empty');
        exit;
    }
}
?>


<!DOCTYPE html>
<html dir="rtl" lang="ar">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>البيع المباشر</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link rel="stylesheet" href="../assets/css/direct_sales.css">

</head>
<body>
    <div class="container-fluid mt-4 px-4">
        <div class="d-flex justify-content-between align-items-center mb-4">
            <div class="d-flex align-items-center gap-3">
                <a href="../index.php" class="btn btn-outline-primary">
                    <i class="fas fa-home me-2"></i>
                    الرئيسية
                </a>
                <h1 class="h3 mb-0"><i class="fas fa-cash-register me-2"></i>نقطة البيع المباشر</h1>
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
                        <div class="row row-cols-1 row-cols-md-2 row-cols-lg-3 row-cols-xl-4 g-4" id="productsGrid">
                            <?php foreach ($items as $item): ?>
                            <?php $outOfStock = $item['quantity'] <= 0; ?>
                            <?php $cardClass = $outOfStock ? 'bg-danger bg-opacity-10 border-danger' : ''; ?>
                            <div class="col-md-3 mb-3">
                                <div class="card h-100 <?php echo $cardClass; ?>">
                                    <div class="card-body d-flex flex-column">
                                        <div class="mb-auto">
                                            <h6 class="card-title mb-2"><?php echo htmlspecialchars($item['name']); ?></h6>
                                            <p class="card-text mb-1"><small class="text-muted">الباركود: <?php echo htmlspecialchars($item['barcode']); ?></small></p>
                                            <p class="card-text mb-2"><small class="text-muted">الكمية: <?php echo $item['quantity']; ?></small></p>
                                            <p class="card-text mb-3 text-start"><strong><?php echo number_format($item['retail_price']); ?> د.ع</strong></p>
                                        </div>
                                        
                                        <?php if ($outOfStock): ?>
                                        <div class="alert alert-danger py-1 mb-2 text-center"><small>نفذت الكمية</small></div>
                                        <button type="button" class="btn btn-secondary w-100" disabled>
                                            <i class="fas fa-cart-plus me-2"></i>اختيار للبيع
                                        </button>
                                        <?php else: ?>
                                        <button type="button" class="btn btn-success w-100" 
                                                onclick="selectItem('<?php echo htmlspecialchars($item['barcode']); ?>', 
                                                '<?php echo htmlspecialchars($item['name']); ?>', 
                                                <?php echo $item['retail_price']; ?>,
                                                <?php echo $item['retail_price']; ?>,
                                                <?php echo $item['retail_price_two'] ?? 0; ?>)">
                                            <i class="fas fa-cart-plus me-2"></i>اختيار للبيع
                                        </button>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            </div>
            
            <div class="col-md-4">
                <!-- نموذج البيع -->
                <div class="card">
                    <div class="card-header bg-success text-white">
                        <h5 class="card-title mb-0"><i class="fas fa-receipt me-2"></i>تنفيذ عملية بيع</h5>
                    </div>
                    <div class="card-body border-bottom">
                        <div class="input-group">
                            <input type="text" id="barcodeInput" class="form-control text-start" placeholder="امسح الباركود أو ابحث عن منتج" autofocus>
                            <span class="input-group-text"><i class="fas fa-barcode"></i></span>
                        </div>
                    </div>
                    <div class="card-body">
                        <form method="POST" id="saleForm">
                            <input type="hidden" name="action" value="make_sale">
                            <input type="hidden" name="barcode" id="selectedBarcode">
                            
                            <div id="selectedItems" class="mb-3">
                                <!-- سيتم إضافة المنتجات هنا -->
                            </div>
                            
                            <div class="mb-4">
                                <label class="form-label">المجموع الكلي</label>
                                <div class="input-group">
                                    <input type="text" id="totalPrice" class="form-control text-start fw-bold fs-5" readonly value="0">
                                    <span class="input-group-text">د.ع</span>
                                </div>
                            </div>

                            <input type="hidden" id="itemsData" name="itemsData" value="[]">
                            
                            <button type="button" class="btn btn-success w-100" onclick="showOrderConfirmation()"><i class="fas fa-check-circle me-2"></i>تنفيذ البيع</button>

                            <!-- نافذة تأكيد الطلب -->
                            <div class="modal fade" id="orderConfirmationModal" tabindex="-1" aria-hidden="true">
                                <div class="modal-dialog modal-lg">
                                    <div class="modal-content">
                                        <div class="modal-header">
                                            <h5 class="modal-title">تفاصيل الطلب</h5>
                                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                        </div>
                                        <div class="modal-body">
                                            <div class="table-responsive">
                                                <table class="table table-bordered">
                                                    <thead class="table-light">
                                                        <tr>
                                                            <th>المنتج</th>
                                                            <th>السعر</th>
                                                            <th>الكمية</th>
                                                            <th>المجموع</th>
                                                        </tr>
                                                    </thead>
                                                    <tbody id="orderItemsList"></tbody>
                                                    <tfoot class="table-light">
                                                        <tr>
                                                            <th colspan="3">المجموع الكلي</th>
                                                            <th id="orderTotalAmount" class="text-start fw-bold fs-5"></th>
                                                        </tr>
                                                    </tfoot>
                                                </table>
                                            </div>
                                        </div>
                                        <div class="modal-footer justify-content-center">
                                            <button type="button" class="btn btn-outline-secondary btn-lg px-5" data-bs-dismiss="modal">
                                                <i class="fas fa-times me-2"></i>إلغاء
                                            </button>
                                            <button type="submit" class="btn btn-success btn-lg px-5" onclick="submitOrder()">
                                                <i class="fas fa-check-circle me-2"></i>تأكيد البيع
                                            </button>
                                        </div>
                                    </div>
                                </div>
                            </div>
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
        // Search functionality
        function searchProducts() {
            var input = document.getElementById('productSearch').value.toLowerCase();
            var cards = document.getElementById('productsGrid').getElementsByClassName('col-md-3');
            
            for (var i = 0; i < cards.length; i++) {
                var productName = cards[i].getElementsByClassName('card-title')[0].textContent.toLowerCase();
                var barcodeElements = cards[i].getElementsByClassName('text-muted');
                var barcode = barcodeElements.length > 0 ? barcodeElements[0].textContent.toLowerCase() : '';
                
                if (productName.includes(input) || barcode.includes(input)) {
                    cards[i].style.display = "";
                } else {
                    cards[i].style.display = "none";
                }
            }
        }

        let selectedItems = [];

        let productsData = {};

        function selectItem(barcode, name, price, retail_price, retail_price_two) {
            // حفظ معلومات المنتج
            if (!productsData[barcode]) {
                productsData[barcode] = {
                    retail_price: parseFloat(retail_price) || parseFloat(price),
                    retail_price_two: parseFloat(retail_price_two) || 0
                };
            }

            // البحث عن المنتج في القائمة
            let existingItem = selectedItems.find(item => item.barcode === barcode);
            
            if (existingItem) {
                // زيادة الكمية للمنتج الموجود
                existingItem.quantity += 1;
            } else {
                // إضافة منتج جديد
                selectedItems.push({
                    barcode: barcode,
                    name: name,
                    price: parseFloat(retail_price) || parseFloat(price),
                    quantity: 1
                });
            }
            
            updateDisplay();
        }

        function calculatePrice(barcode, quantity) {
            const product = productsData[barcode];
            if (!product) return 0;

            const retail_price = product.retail_price || 0;
            const retail_price_two = product.retail_price_two || 0;

            // إذا لم يكن هناك سعر للقطعتين، استخدم السعر العادي
            if (!retail_price_two || retail_price_two === 0) {
                return retail_price;
            }

            // حساب السعر بناءً على الأزواج
            const pairs = Math.floor(quantity / 2); // عدد الأزواج
            const singles = quantity % 2; // عدد القطع المفردة

            // حساب السعر الإجمالي
            const pairsTotal = pairs * retail_price_two;
            const singlesTotal = singles * retail_price;
            const totalPrice = pairsTotal + singlesTotal;

            return totalPrice / quantity; // متوسط السعر للقطعة الواحدة
        }

        function updateDisplay() {
            const container = document.getElementById('selectedItems');
            container.innerHTML = '';
            let total = 0;
            
            selectedItems.forEach((item, index) => {
                // حساب السعر الإجمالي الصحيح للمنتج
                const product = productsData[item.barcode];
                const retail_price = product ? product.retail_price : item.price;
                const retail_price_two = product ? product.retail_price_two : 0;
                
                let itemTotal = 0;
                if (retail_price_two && retail_price_two > 0) {
                    const pairs = Math.floor(item.quantity / 2);
                    const singles = item.quantity % 2;
                    itemTotal = (pairs * retail_price_two) + (singles * retail_price);
                } else {
                    itemTotal = item.quantity * retail_price;
                }
                
                total += itemTotal;
                
                const itemHtml = `
                    <div class="card mb-2">
                        <div class="card-body p-2">
                            <div class="d-flex justify-content-between align-items-center">
                                <div>
                                    <h6 class="mb-1">${item.name}</h6>
                                    <small class="text-muted">السعر للقطعة: ${retail_price.toLocaleString()} د.ع</small>
                                    ${retail_price_two > 0 ? `<br><small class="text-info">سعر القطعتين: ${retail_price_two.toLocaleString()} د.ع</small>` : ''}
                                </div>
                                <div class="d-flex align-items-center">
                                    <input type="number" class="form-control form-control-sm" style="width: 70px"
                                           value="${item.quantity}" min="1" 
                                           onchange="updateItemQuantity(${index}, this.value)">
                                    <button class="btn btn-sm btn-danger ms-2" onclick="removeItem(${index})">
                                        <i class="fas fa-times"></i>
                                    </button>
                                </div>
                            </div>
                            <div class="text-start mt-1">
                                <small class="text-success fw-bold">المجموع: ${itemTotal.toLocaleString()} د.ع</small>
                            </div>
                        </div>
                    </div>
                `;
                container.innerHTML += itemHtml;
            });

            document.getElementById('totalPrice').value = total.toLocaleString();
            
            // تحديث بيانات المنتجات للإرسال مع الأسعار الصحيحة
            const itemsForSubmit = selectedItems.map(item => {
                const product = productsData[item.barcode];
                const retail_price = product ? product.retail_price : item.price;
                const retail_price_two = product ? product.retail_price_two : 0;
                
                let totalPrice = 0;
                if (retail_price_two && retail_price_two > 0) {
                    const pairs = Math.floor(item.quantity / 2);
                    const singles = item.quantity % 2;
                    totalPrice = (pairs * retail_price_two) + (singles * retail_price);
                } else {
                    totalPrice = item.quantity * retail_price;
                }
                
                return {
                    ...item,
                    price: totalPrice / item.quantity // متوسط السعر للقطعة
                };
            });
            
            document.getElementById('itemsData').value = JSON.stringify(itemsForSubmit);
        }

        function updateItemQuantity(index, newQuantity) {
            if (newQuantity > 0) {
                const item = selectedItems[index];
                item.quantity = parseInt(newQuantity);
                // تحديث السعر بناءً على الكمية الجديدة سيتم في updateDisplay
                updateDisplay();
            }
        }

        function removeItem(index) {
            selectedItems.splice(index, 1);
            updateDisplay();
        }

        function showOrderConfirmation() {
            if (selectedItems.length === 0) {
                showAlert('الرجاء اختيار منتج واحد على الأقل', 'warning');
                return;
            }

            const tbody = document.getElementById('orderItemsList');
            tbody.innerHTML = '';
            let total = 0;

            selectedItems.forEach(item => {
                const product = productsData[item.barcode];
                const retail_price = product ? product.retail_price : item.price;
                const retail_price_two = product ? product.retail_price_two : 0;
                
                let itemTotal = 0;
                if (retail_price_two && retail_price_two > 0) {
                    const pairs = Math.floor(item.quantity / 2);
                    const singles = item.quantity % 2;
                    itemTotal = (pairs * retail_price_two) + (singles * retail_price);
                } else {
                    itemTotal = item.quantity * retail_price;
                }
                
                total += itemTotal;
                const avgPrice = itemTotal / item.quantity;

                tbody.innerHTML += `
                    <tr>
                        <td>${item.name}</td>
                        <td class="text-start">${avgPrice.toLocaleString()} د.ع</td>
                        <td class="text-center">${item.quantity}</td>
                        <td class="text-start">${itemTotal.toLocaleString()} د.ع</td>
                    </tr>
                `;
            });

            document.getElementById('orderTotalAmount').textContent = `${total.toLocaleString()} د.ع`;
            const modal = new bootstrap.Modal(document.getElementById('orderConfirmationModal'));
            modal.show();
        }

        // دعم قارئ الباركود
        let lastKeypressTime = 0;
        let barcodeBuffer = '';
        let lastBarcode = '';

        document.getElementById('barcodeInput').addEventListener('input', function(e) {
            const currentTime = new Date().getTime();
            const barcode = this.value.trim();
            
            if (currentTime - lastKeypressTime > 100) {
                barcodeBuffer = '';
            }
            
            barcodeBuffer += e.data || '';
            lastKeypressTime = currentTime;
            
            if (barcode.length >= 4 && barcode !== lastBarcode) {
                // البحث عن المنتج بالباركود
                const foundItem = findItemByBarcode(barcode);
                if (foundItem) {
                    selectItem(foundItem.barcode, foundItem.name, foundItem.retail_price, foundItem.retail_price, foundItem.retail_price_two);
                    lastBarcode = barcode;
                    setTimeout(() => { 
                        this.value = ''; 
                        lastBarcode = ''; 
                    }, 100);
                }
            }
        });

        function findItemByBarcode(barcode) {
            const items = <?php echo json_encode($items); ?>;
            return items.find(item => item.barcode === barcode && item.quantity > 0);
        }

        function submitOrder() {
            const form = document.querySelector('form');
            form.submit();
        }

        // دالة لعرض التنبيهات
        function showAlert(message, type) {
            const alertDiv = document.createElement('div');
            alertDiv.className = `alert alert-${type} alert-dismissible fade show`;
            alertDiv.role = 'alert';
            alertDiv.innerHTML = `
                ${message}
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            `;
            
            const container = document.querySelector('.container-fluid') || document.body;
            if (container && container.firstChild) {
                container.insertBefore(alertDiv, container.firstChild);
            } else if (container) {
                container.appendChild(alertDiv);
            }
            
            setTimeout(() => {
                if (alertDiv && alertDiv.parentNode) {
                    alertDiv.remove();
                }
            }, 5000);
        }

        // رسائل نجاح وخطأ عملية البيع
        const urlParams = new URLSearchParams(window.location.search);
        if (urlParams.get('success') === '1') {
            showAlert('تم تنفيذ عملية البيع بنجاح', 'success');
        } else if (urlParams.get('error') === 'quantity') {
            showAlert('الكمية المطلوبة غير متوفرة في المخزون', 'danger');
        } else if (urlParams.get('error') === 'empty') {
            showAlert('الرجاء اختيار منتج واحد على الأقل', 'warning');
        } else if (urlParams.get('error') === 'database') {
            const msg = urlParams.get('msg') || 'حدث خطأ فني في قاعدة البيانات';
            showAlert('خطأ في قاعدة البيانات: ' + decodeURIComponent(msg), 'danger');
        }
    </script>
</body>
</html>
