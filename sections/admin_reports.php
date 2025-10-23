<?php
session_start();
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);

error_reporting(E_ALL);
$filter_type = $_GET['filter_type'] ?? 'all';

require_once '../includes/config.php';
require_once '../includes/db.php';

// 🔒 تحقق من دور المستخدم
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    header("Location: ../index.php");
    exit;
}

$conn = dbConnect();

// 📅 نطاق التاريخ
$start_date = $_GET['start_date'] ?? date('Y-m-d', strtotime('-30 days'));
$end_date = $_GET['end_date'] ?? date('Y-m-d');

// 📦 قراءة المنتجات
$items = [];
$itemMap = []; // للتسريع
$result = $conn->query("SELECT * FROM items");
while ($row = $result->fetch_assoc()) {
    $items[] = $row;
    $itemMap[$row['barcode']] = $row;
}

// 💰 قراءة المبيعات
$sales = [];
$result = $conn->query("SELECT * FROM sales WHERE DATE(date) BETWEEN '$start_date' AND '$end_date'");
while ($row = $result->fetch_assoc()) {
    $sales[] = $row;
}
// 💡 قراءة طلبات التوصيل وإضافتها إلى العمليات
$delivery_orders = [];
$result = $conn->query("SELECT * FROM delivery_orders WHERE DATE(date) BETWEEN '$start_date' AND '$end_date'");
while ($row = $result->fetch_assoc()) {
    $delivery_orders[] = $row;
}

$delivery_items = [];
foreach ($delivery_orders as $order) {
    $order_id = $order['id'];
    $items_result = $conn->query("SELECT * FROM delivery_items WHERE order_id = '" . $conn->real_escape_string($order_id) . "'");
    while ($item_row = $items_result->fetch_assoc()) {
        $item_row['order_date'] = $order['date'];
        $item_row['delivery_fee'] = $order['delivery_fee'];
        $delivery_items[] = $item_row;
    }
}

// تعبئة بيانات التصحيح للمطورين للمبيعات
$_SESSION['debug_sales'] = [];
foreach ($sales as $sale) {
    $_SESSION['debug_sales'][] = [
        'id' => $sale['id'],
        'date' => $sale['date'],
        'type' => $sale['type'],
        'is_return' => (isset($sale['is_return']) && $sale['is_return'] == 1),
        'total_price' => $sale['total_price'],
        'quantity' => $sale['quantity']
    ];
}

// 💸 قراءة المصاريف
$expenses = [];
$result = $conn->query("SELECT * FROM expenses WHERE DATE(date) BETWEEN '$start_date' AND '$end_date'");
while ($row = $result->fetch_assoc()) {
    $expenses[] = $row;
}

// � حساب تكلفة التوصيل
// جمع مبلغ التوصيل من المبيعات والرواجع معًا
$total_delivery_fees = 0;
$result = $conn->query("SELECT SUM(delivery_fee) as total_delivery_fee FROM sales WHERE DATE(date) BETWEEN '$start_date' AND '$end_date'");
if ($result && ($row = $result->fetch_assoc())) {
    $total_delivery_fees = (float)$row['total_delivery_fee'];
}
// أضف مبلغ التوصيل من الرواجع

// �🔁 قراءة المرتجعات
$returns = [];
$result = $conn->query("SELECT * FROM returns WHERE DATE(date) BETWEEN '$start_date' AND '$end_date'");
while ($row = $result->fetch_assoc()) {
    $returns[] = $row;
}
// أضف مبلغ التوصيل من الرواجع
if (!empty($returns)) {
    foreach ($returns as $return) {
        if (isset($return['delivery']) && is_array($return['delivery']) && isset($return['delivery']['total'])) {
            $total_delivery_fees += (float)$return['delivery']['total'];
        }
    }
}

// 🔢 الحسابات الأساسية
$total_sales = 0;
$total_items_sold = 0;
$total_wholesale_cost = 0;
$total_returns = 0;
$total_returned_items = 0;
$total_returns_cost = 0;
$total_returns_profit_loss = 0;
// إضافة متغير لحساب تكلفة البضاعة لطلبات التوصيل
$total_delivery_wholesale_cost = 0;

// 💰 توزيع المبيعات حسب النوع
$sales_by_type = [
    'direct' => ['count' => 0, 'amount' => 0, 'cost' => 0],
    'delivery' => ['count' => 0, 'amount' => 0, 'cost' => 0],
    'wholesale' => ['count' => 0, 'amount' => 0, 'cost' => 0]
];

// Helper for safe division
function safe_percent($num, $den) {
    return ($den > 0) ? ($num / $den) * 100 : 0;
}

// Reset all type totals for net sales
$net_sales_by_type = [
    'direct' => 0,
    'delivery' => 0,
    'wholesale' => 0
];

// إصلاح حساب تكلفة البضاعة حسب النوع
foreach ($sales as $sale) {
    $quantity = (int)$sale['quantity'];
    $total_price = (float)$sale['total_price'];
    $type = $sale['type'];
    $is_return = isset($sale['is_return']) && $sale['is_return'] == 1;

    // جلب المنتجات المرتبطة بالمبيعة
    $sale_id = isset($sale['id']) ? $sale['id'] : null;
    $sale_items_cost = 0;
    if ($sale_id) {
        $items_query = $conn->query("SELECT barcode, quantity FROM sale_items WHERE sale_id = '" . $conn->real_escape_string($sale_id) . "'");
        if ($items_query && $items_query->num_rows > 0) {
            while ($item_row = $items_query->fetch_assoc()) {
                $barcode = $item_row['barcode'];
                $item_qty = (int)$item_row['quantity'];
                $wholesale_price = ($barcode && isset($itemMap[$barcode]['wholesale_price'])) ? (float)$itemMap[$barcode]['wholesale_price'] : 0;
                $sale_items_cost += $wholesale_price * $item_qty;
            }
        }
    }

    if ($is_return || $total_price < 0) {
        $total_returns += abs($total_price);
        if (isset($net_sales_by_type[$type])) {
            $net_sales_by_type[$type] -= abs($total_price);
        }
        $total_wholesale_cost -= $sale_items_cost;
        if (isset($sales_by_type[$type])) {
            $sales_by_type[$type]['cost'] -= $sale_items_cost;
        }
    } else {
        $total_sales += $total_price;
        $total_items_sold += $quantity;
        if (isset($sales_by_type[$type])) {
            $sales_by_type[$type]['count']++;
            $sales_by_type[$type]['amount'] += $total_price;
            $sales_by_type[$type]['cost'] += $sale_items_cost;
        }
        if (isset($net_sales_by_type[$type])) {
            $net_sales_by_type[$type] += $total_price;
        }
        $total_wholesale_cost += $sale_items_cost;
    }
}

// إضافة عمليات طلبات التوصيل إلى تفاصيل المبيعات حسب النوع
// لا تجمع تفاصيل delivery_items هنا حتى لا تتكرر في التقارير، فقط استخدم ملخص المبيعات من sales

// 🏪 حساب المخزون الحالي
$current_stock_count = 0;
$current_stock_cost = 0;
foreach ($items as $item) {
    $quantity = (int)$item['quantity'];
    $wholesale_price = (float)$item['wholesale_price'];
    $current_stock_count += $quantity;
    $current_stock_cost += $quantity * $wholesale_price;
}

// 🔁 حساب المرتجعات من جدول returns
foreach ($returns as $return) {
    $total_returned_items += (int)$return['total_items'];
    $total_returns_cost += (float)$return['total_cost'];
    $total_returns_profit_loss += (float)$return['total_amount'] - (float)$return['total_cost'];
}

// 💸 حساب المصاريف
$total_expenses = 0;
foreach ($expenses as $expense) {
    $total_expenses += (float)$expense['amount'];
}


// 📈 الربح
$total_net_sales = $total_sales - $total_returns;
$total_net_items_sold = $total_items_sold - $total_returned_items;

// تصحيح حساب الربح الإجمالي: الربح الإجمالي = صافي المبيعات (بعد المرتجعات) - تكلفة البضاعة المباعة فقط
$gross_profit = $total_net_sales - $total_wholesale_cost;

// الربح الصافي = صافي المبيعات - تكلفة البضاعة المباعة - المصاريف
$net_profit = $total_net_sales - $total_wholesale_cost - $total_expenses;

// 🗓️ تحديث تقرير اليوم
$today = date('Y-m-d');
$stmt = $conn->prepare("
    INSERT INTO daily_reports (date, sales_total, items_sold, returns_total, returns_count, net_profit)
    VALUES (?, ?, ?, ?, ?, ?)
    ON DUPLICATE KEY UPDATE 
        sales_total = VALUES(sales_total),
        items_sold = VALUES(items_sold),
        returns_total = VALUES(returns_total),
        returns_count = VALUES(returns_count),
        net_profit = VALUES(net_profit)
");
$stmt->bind_param("siddid", $today, $total_sales, $total_items_sold, $total_returns, $total_returned_items, $net_profit);
$stmt->execute();
$stmt->close();


?>

<!DOCTYPE html>
<html dir="rtl" lang="ar">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>التقارير</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body>
    <div class="container mt-4">
        <h1 class="mb-4">تقارير المبيعات والأرباح</h1>
        
        <!-- نموذج الفلترة -->
        <div class="card mb-4">
            <div class="card-body">
                <form method="GET" class="row g-3">
                    <div class="col-md-3">
                        <label class="form-label">من تاريخ</label>
                        <input type="date" name="start_date" class="form-control" value="<?php echo $start_date; ?>">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label">إلى تاريخ</label>
                        <input type="date" name="end_date" class="form-control" value="<?php echo $end_date; ?>">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label">نوع المبيعات</label>
                        <select name="filter_type" class="form-control">
                            <option value="all" <?php echo $filter_type === 'all' ? 'selected' : ''; ?>>الكل</option>
                            <option value="direct" <?php echo $filter_type === 'direct' ? 'selected' : ''; ?>>مبيعات مباشرة</option>
                            <option value="delivery" <?php echo $filter_type === 'delivery' ? 'selected' : ''; ?>>طلبات توصيل</option>
                            <option value="wholesale" <?php echo $filter_type === 'wholesale' ? 'selected' : ''; ?>>مبيعات جملة</option>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label">&nbsp;</label>
                        <button type="submit" class="btn btn-primary w-100">تطبيق الفلتر</button>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label">&nbsp;</label>
            <a href="export_excel.php?start_date=<?php echo $start_date; ?>&end_date=<?php echo $end_date; ?>&filter_type=<?php echo $filter_type; ?>" class="btn btn-success">
    <i class="fas fa-file-excel"></i> تصدير إلى Excel
</a>
    <i class="fas fa-file-excel"></i> تصدير إلى Excel
</a>

                    </div>
                </form>
            </div>
        </div>
        
        <!-- ملخص الإحصائيات -->
        <div class="row mb-4">
            <div class="col-md-3 mb-3">
                <div class="card bg-primary text-white">
                    <div class="card-body">
                        <h5 class="card-title">إجمالي المبيعات (بعد المرتجعات)</h5>
                        <h3 class="card-text"><?php 
                            $recalculated_net_sales = $total_sales;
                            echo number_format($recalculated_net_sales) . ' د.ع'; 
                        ?></h3>
                        <?php if (isset($_SESSION['debug_save_status'])): ?>
                            <small class="text-white-50">تم تحديث التقارير: <?php echo $_SESSION['debug_save_status']['reports_saved'] ? 'نعم' : 'لا'; ?></small>
                        <?php endif; ?>
                        <div class="mt-2 small text-white-50">
                            <div>إجمالي المبيعات: <?php echo number_format($total_sales); ?> د.ع</div>
                            <div>إجمالي المرتجعات: <?php echo number_format($total_returns); ?> د.ع</div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-md-3 mb-3">
                <div class="card bg-success text-white">
                    <div class="card-body">
                        <h5 class="card-title">عدد القطع المباعة (بعد المرتجعات)</h5>
                        <h3 class="card-text"><?php echo number_format($total_net_items_sold); ?></h3>
                    </div>
                </div>
            </div>
            <div class="col-md-3 mb-3">
                <div class="card bg-info text-white">
                    <div class="card-body">
                        <h5 class="card-title">عدد القطع بالمخزن</h5>
                        <h3 class="card-text"><?php echo number_format($current_stock_count); ?></h3>
                    </div>
                </div>
            </div>
            <div class="col-md-3 mb-3">
                <div class="card bg-warning text-dark">
                    <div class="card-body">
                        <h5 class="card-title">تكلفة البضاعة بالمخزن</h5>
                        <h3 class="card-text"><?php echo formatIQD($current_stock_cost); ?></h3>
                        <div class="mt-2 small text-dark">
                            <div>تكلفة البضاعة المباعة: <?php echo formatIQD($total_wholesale_cost); ?></div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-md-3 mb-3">
                <div class="card bg-danger text-white">
                    <div class="card-body">
                        <h5 class="card-title">إجمالي المصاريف</h5>
                        <h3 class="card-text"><?php echo formatIQD($total_expenses); ?></h3>
                        <div class="mt-2 small text-white-50">
                            <div>تفاصيل المصاريف:</div>
                            <?php foreach ($expenses as $expense): ?>
                                <div><?php echo htmlspecialchars($expense['description'] ?? $expense['type'] ?? ''); ?>: <?php echo formatIQD($expense['amount']); ?></div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-md-3 mb-3">
                <div class="card bg-secondary text-white">
                    <div class="card-body">
                        <h5 class="card-title">عدد القطع المرتجعة</h5>
                        <h3 class="card-text"><?php echo number_format($total_returned_items); ?></h3>
                    </div>
                </div>
            </div>
            <div class="col-md-3 mb-3">
                <div class="card bg-dark text-white">
                    <div class="card-body">
                        <h5 class="card-title">خسارة المرتجعات</h5>
                        <h3 class="card-text"><?php echo formatIQD($total_returns_profit_loss); ?></h3>
                        <small>الفرق بين سعر البيع وسعر الجملة</small>
                    </div>
                </div>
            </div>
            <div class="col-md-3 mb-3">
                <div class="card bg-dark text-white">
                    <div class="card-body">
                        <h5 class="card-title">إجمالي الرواجع</h5>
                        <h3 class="card-text"><?php echo formatIQD($total_returns); ?></h3>
                    </div>
                </div>
            </div>
            <div class="col-md-3 mb-3">
                <div class="card bg-info text-white">
                    <div class="card-body">
                        <h5 class="card-title">صافي الربح</h5>
                        <h3 class="card-text"><?php echo formatIQD($net_profit); ?></h3>
                        <small>بعد خصم المصاريف وتكلفة البضاعة والرواجع</small>
                    </div>
                </div>
            </div>
        </div>
        
        <!-- تفاصيل المبيعات حسب النوع -->
        <div class="row mb-4">
            <div class="col-md-12">
                <div class="card">
                    <div class="card-header bg-primary text-white">
                        <h5 class="card-title mb-0"><i class="fas fa-chart-line me-2"></i>ملخص المبيعات</h5>
                    </div>
                    <div class="card-body">
                        <div class="row">
                            <div class="col-md-6">
                                <div class="card border-0 bg-light">
                                    <div class="card-body">
                                        <h6 class="card-title text-muted mb-3">إجمالي المبيعات</h6>
                                        <div class="d-flex justify-content-between align-items-center">
                                            <div>
                                                <h3 class="mb-0"><?php echo number_format($total_net_sales); ?> د.ع</h3>
                                                <small class="text-muted"><?php echo number_format($total_net_items_sold); ?> قطعة</small>
                                            </div>
                                            <i class="fas fa-shopping-cart fa-2x text-primary opacity-50"></i>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="card border-0 bg-light">
                                    <div class="card-body">
                                        <h6 class="card-title text-muted mb-3">صافي المبيعات (بعد المرتجعات)</h6>
                                        <div class="d-flex justify-content-between align-items-center">
                                            <div>
                                                <h3 class="mb-0"><?php echo number_format($total_net_sales); ?> د.ع</h3>
                                                <small class="text-muted"><?php echo number_format($total_net_items_sold); ?> قطعة</small>
                                            </div>
                                            <i class="fas fa-calculator fa-2x text-success opacity-50"></i>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="row mb-4">
            <div class="col-md-12">
                <div class="card">
                    <div class="card-header">
                        <h5 class="card-title">تفاصيل المبيعات حسب النوع</h5>
                    </div>
                    <div class="card-body">
                        <div class="table-responsive">
                            <table class="table table-striped">
                                <thead>
                                    <tr>
                                        <th>نوع المبيعات</th>
                                        <th>عدد العمليات</th>
                                        <th>إجمالي المبيعات</th>
                                        <th>تكلفة البضاعة</th>
                                        <th>الربح الإجمالي</th>
                                        <th>النسبة من الإجمالي</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($sales_by_type as $type => $data): ?>
                                    <tr>
                                        <td>
                                            <?php
                                            $type_names = [
                                                'direct' => 'مبيعات مباشرة',
                                                'delivery' => 'طلبات توصيل',
                                                'wholesale' => 'مبيعات جملة'
                                            ];
                                            echo $type_names[$type];
                                            ?>
                                        </td>
                                        <td><?php echo number_format($data['count']); ?></td>
                                        <td><?php echo number_format($data['amount']) . ' د.ع'; ?></td>
                                        <td><?php echo number_format($data['cost']) . ' د.ع'; ?></td>
                                        <td><?php echo number_format(isset($data['amount']) && isset($data['cost']) ? ($data['amount'] - $data['cost']) : 0) . ' د.ع'; ?></td>
                                        <td>
                                            <?php
                                            // استخدم صافي المبيعات بعد المرتجعات لحساب النسبة من الإجمالي
                                            $net_total = array_sum($net_sales_by_type);
                                            $percent = isset($net_sales_by_type[$type]) && $net_total > 0 ? safe_percent($net_sales_by_type[$type], $net_total) : 0;
                                            echo number_format($percent, 1) . '%';
                                            ?>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- تفاصيل الرواجع -->
        <div class="row mb-4">
            <div class="col-md-12">
                <div class="card">
                    <div class="card-header">
                        <h5 class="card-title">تفاصيل الرواجع</h5>
                    </div>
                    <div class="card-body">
                        <div class="table-responsive">
                            <table class="table table-striped">
                                <thead>
                                    <tr>
                                        <th>التاريخ</th>
                                        <th>المنتجات</th>
                                        <th>عدد القطع</th>
                                        <th>تكلفة البضاعة</th>
                                        <th>الإجمالي</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php
                                    // فلترة الرواجع حسب التاريخ
                                    $filtered_returns = array_filter($returns, function($return) use ($start_date, $end_date) {
                                        if (!isset($return['date'])) return false;
                                        $return_date = substr($return['date'], 0, 10);
                                        return $return_date >= $start_date && $return_date <= $end_date;
                                    });

                                    foreach ($filtered_returns as $return) {
    $items_count = 0;
    $items_cost = 0;
    $items_wholesale_cost = 0;
    $items_details = [];
    $return_id = isset($return['id']) ? $return['id'] : null;
    if ($return_id) {
        $items_query = $conn->query("SELECT * FROM return_items WHERE return_id = '" . $conn->real_escape_string($return_id) . "'");
        if ($items_query && $items_query->num_rows > 0) {
            while ($item_row = $items_query->fetch_assoc()) {
                $name = '';
                $barcode = isset($item_row['barcode']) ? $item_row['barcode'] : '';
                if (isset($item_row['name']) && $item_row['name']) {
                    $name = $item_row['name'];
                } elseif ($barcode && isset($itemMap[$barcode]) && isset($itemMap[$barcode]['name'])) {
                    $name = $itemMap[$barcode]['name'];
                } elseif ($barcode) {
                    $barcode_escaped = $conn->real_escape_string($barcode);
                    $item_result = $conn->query("SELECT name FROM items WHERE barcode = '$barcode_escaped' LIMIT 1");
                    if ($item_result && $item_result->num_rows > 0) {
                        $item_data = $item_result->fetch_assoc();
                        $name = $item_data['name'];
                    } else {
                        $name = '- <span class=\"text-danger\">[' . htmlspecialchars($barcode) . ']</span>';
                    }
                } else {
                    $name = '<span class=\"text-danger\">منتج غير معروف</span>';
                }
                $quantity = isset($item_row['quantity']) ? (int)$item_row['quantity'] : 0;
                $price = isset($item_row['price']) && $item_row['price'] > 0 ? (float)$item_row['price'] : (isset($item_row['sale_price']) ? (float)$item_row['sale_price'] : 0);
                $items_count += $quantity;
                $items_cost += $price * $quantity;
                $wholesale_price = ($barcode && isset($itemMap[$barcode]['wholesale_price'])) ? (float)$itemMap[$barcode]['wholesale_price'] : 0;
                $items_wholesale_cost += $wholesale_price * $quantity;
                $items_details[] = $name . ' × ' . $quantity . ' = ' . formatIQD($price * $quantity);
            }
        } else {
            $items_details[] = '<span class="text-danger">لا توجد بيانات منتجات مرتجعة لهذا الإرجاع</span>';
        }
    } else {
        $items_details[] = '<span class="text-danger">معرف الإرجاع غير معروف</span>';
    }
    // عرض مبلغ التوصيل فقط إذا كان نوع المرتجع توصيل
    $delivery_amount = 0;
    $show_delivery = false;
    if (isset($return['type']) && $return['type'] === 'delivery' && isset($return['delivery_fees'])) {
        $delivery_amount = (float)$return['delivery_fees'];
        $show_delivery = true;
    }
    ?>
    <tr>
        <td><?php echo isset($return['date']) ? date('Y-m-d', strtotime($return['date'])) : ''; ?></td>
        <td>
            <small><?php echo implode('<br>', $items_details); ?></small>
        </td>
        <td><?php echo number_format((int)$items_count); ?></td>
        <td><?php echo number_format((float)$items_wholesale_cost) . ' د.ع'; ?></td>
        <td><strong><?php echo number_format((float)($return['total_amount'] ?? 0)) . ' د.ع'; ?></strong></td>
    </tr>
    <?php
                                    }
                                    ?>
                                </tbody>
                                <tfoot>
                                    <tr class="table-dark">
                                        <td><strong>الإجمالي</strong></td>
                                        <td>-</td>
                                        <td><strong><?php echo number_format((int)$total_returned_items); ?></strong></td>
                                        <?php
                                        // إعادة حساب إجمالي تكلفة الجملة للمرتجعات
                                        $total_returns_wholesale_cost = 0;
                                        foreach ($filtered_returns as $return) {
                                            $return_id = isset($return['id']) ? $return['id'] : null;
                                            if ($return_id) {
                                                $items_query = $conn->query("SELECT * FROM return_items WHERE return_id = '" . $conn->real_escape_string($return_id) . "'");
                                                while ($item_row = $items_query->fetch_assoc()) {
                                                    $barcode = isset($item_row['barcode']) ? $item_row['barcode'] : '';
                                                    $quantity = isset($item_row['quantity']) ? (int)$item_row['quantity'] : 0;
                                                    $wholesale_price = ($barcode && isset($itemMap[$barcode]['wholesale_price'])) ? (float)$itemMap[$barcode]['wholesale_price'] : 0;
                                                    $total_returns_wholesale_cost += $wholesale_price * $quantity;
                                                }
                                            }
                                        }
                                        ?>
                                        <td><strong><?php echo number_format((float)$total_returns_wholesale_cost) . ' د.ع'; ?></strong></td>
                                        <td><strong><?php echo number_format((float)$total_returns) . ' د.ع'; ?></strong></td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        

        
        <!-- قسم معلومات التصحيح للمطورين -->
        <!-- قسم توضيحي قبل التصحيح للمطورين -->
        <div class="row mb-4">
            <div class="col-md-12">
                <div class="card">
                    <div class="card-header bg-dark text-white">
                        <h5>معلومات التصحيح للمطورين</h5>
                    </div>
                    <div class="card-body">
                        <!-- قسم توضيحي مثل الصورة بالضبط -->
                        <div class="row mb-3">
                            <div class="col-md-4">
                                <div class="alert text-center" style="background:#d1ecf1;color:#0c5460;">
                                    <strong>إجمالي المبيعات:</strong> <?php echo number_format($total_sales); ?> د.ع
                                </div>
                            </div>
                            <div class="col-md-4">
                                <div class="alert text-center" style="background:#fff3cd;color:#856404;">
                                    <strong>إجمالي المرتجعات:</strong> <?php echo number_format($total_returns); ?> د.ع
                                </div>
                            </div>
                            <div class="col-md-4">
                                <div class="alert text-center" style="background:#d4edda;color:#155724;">
                                    <strong>صافي المبيعات:</strong> <?php echo number_format($total_sales - $total_returns); ?> د.ع
                                </div>
                            </div>
                        </div>

                        <!-- مربع أحمر كبير لتفاصيل المرتجعات المحسوبة -->
                        <?php if (isset($_SESSION['debug_returns']) && !empty($_SESSION['debug_returns'])): ?>
                        <div class="row mb-3">
                            <div class="col-12">
                                <div class="p-3" style="background:#f8d7da;border-radius:8px;border:1px solid #f5c2c7;">
                                    <h6 class="mb-3" style="color:#842029;"><strong>تفصيل المرتجعات المحسوبة:</strong></h6>
                                    <ul style="list-style: disc inside;">
                                    <?php foreach ($_SESSION['debug_returns'] as $return): ?>
                                        <li style="margin-bottom:4px;color:#842029;">
                                            <span>المعرف:</span> <span style="font-weight:bold;"> <?php echo htmlspecialchars($return['id']); ?> </span>
                                            | <span>التاريخ:</span> <span><?php echo htmlspecialchars($return['date']); ?></span>
                                            | <span>القيمة الأصلية:</span> <span><?php echo number_format($return['total_price']); ?> د.ع</span>
                                            | <span>القيمة المطلقة:</span> <span><?php echo number_format($return['abs_price']); ?> د.ع</span>
                                        </li>
                                    <?php endforeach; ?>
                                    </ul>
                                    <div class="mt-2" style="color:#842029;">
                                        <strong>إجمالي المرتجعات المحسوبة:</strong> <?php echo number_format($total_returns); ?> د.ع
                                    </div>
                                </div>
                            </div>
                        </div>
                        <?php endif; ?>

                        <!-- جدول تفاصيل المبيعات والمرتجعات -->
                        <h6 class="mt-4">تفاصيل المبيعات و المرتجعات:</h6>
                        <div class="table-responsive">
                            <table class="table table-sm table-striped" style="background:#fff;">
                                <thead>
                                    <tr>
                                        <th>المعرف</th>
                                        <th>التاريخ</th>
                                        <th>النوع</th>
                                        <th>مرتجع؟</th>
                                        <th>السعر</th>
                                        <th>الكمية</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (isset($_SESSION['debug_sales']) && is_array($_SESSION['debug_sales'])): ?>
                                        <?php foreach ($_SESSION['debug_sales'] as $debug_sale): ?>
    <tr <?php echo $debug_sale['is_return'] ? 'style="background:#f8d7da;color:#842029;"' : ''; ?> >
        <td><?php echo htmlspecialchars($debug_sale['id']); ?></td>
        <td><?php echo htmlspecialchars($debug_sale['date']); ?></td>
        <td><?php echo htmlspecialchars($debug_sale['type']); ?></td>
        <td><?php echo $debug_sale['is_return'] ? 'نعم' : 'لا'; ?></td>
        <td><?php echo number_format($debug_sale['total_price'] !== null ? (float)$debug_sale['total_price'] : 0); ?> د.ع</td>
        <td><?php echo number_format($debug_sale['quantity'] !== null ? (float)$debug_sale['quantity'] : 0); ?></td>
    </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        
        <div class="mt-3">
            <a href="admin.php" class="btn btn-secondary">عودة</a>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>

<?php
$conn->close();
?>