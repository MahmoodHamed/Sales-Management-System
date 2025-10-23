<?php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

session_start();
require_once 'includes/config.php';
require_once 'includes/db.php';

$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['section']) || !isset($_POST['password'])) {
        error_log("Missing required fields");
        $error = 'جميع الحقول مطلوبة';
    }else{
    $role = $_POST['section'] ?? '';
    $pass = $_POST['password'] ?? '';

    if (empty($role) || empty($pass)) {
        $error = "❌ الرجاء إدخال الدور وكلمة المرور.";
    } else {
        $conn = dbConnect();
        if ($conn->connect_error) {
            $error = "⚠️ فشل الاتصال بقاعدة البيانات.";
        } else {
            $username = getUsernameByRoleAndPassword($role, $pass, $conn);
            if ($username) {
                $_SESSION['username'] = $username;
                $_SESSION['role'] = $role;
                $success = "✅ تم تسجيل الدخول بنجاح كـ <strong>$username</strong>";

                                        
                
                $redirect_url = "sections/{$role}.php";
                $absolute_path = __DIR__ . "/sections/{$role}.php";
                error_log("Checking file at absolute path: " . $absolute_path);
                if (file_exists($absolute_path)) {
                error_log("Target file exists, redirecting to: {$redirect_url}");
                header("Location: {$redirect_url}", true, 302);
                exit();
                } else {
                    error_log("Target file does not exist: " . $redirect_url);
                     $error = 'خطأ في الوصول إلى الصفحة المطلوبة';
                }

            } else {
                $error = "كلمة المرور غير صحيحة'";
            }
            $conn->close();
        }
    }
}
}
?>
<!DOCTYPE html>
<html dir="rtl" lang="ar">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>نظام إدارة مبيعات فريحة</title>
    
        <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link rel="stylesheet" href="assets/css/style.css">
</head>
<body>
    <div class="container">
        <h1 class="text-center mb-4">نظام إدارة مبيعات فريحة</h1>
        
        <?php if (isset($success_message)): ?>
    <div class="alert alert-success text-center">
        <?php echo $success_message; ?>
    </div>
        <?php endif; ?>

<?php if ($error): ?>
    <div class="alert alert-danger text-center">
        <?php echo $error; ?>
    </div>
<?php endif; ?>


        <div class="row justify-content-center">
            <div class="col-md-8">
                <div class="row g-4">
                    <div class="col-md-6">
                        <div class="card section-card" data-section="admin">
                            <div class="card-body text-center">
                                <i class="section-icon fas fa-cogs"></i>
                                <h5 class="card-title">قسم الإدارة</h5>
                                <p class="card-text">إدارة المخزون، التقارير، والموظفين</p>
                            </div>
                        </div>
                    </div>
                    
                    <div class="col-md-6">
                        <div class="card section-card" data-section="direct_sales">
                            <div class="card-body text-center">
                                <i class="section-icon fas fa-cash-register"></i>
                                <h5 class="card-title">البيع المباشر</h5>
                                <p class="card-text">نقطة البيع المباشر للعملاء</p>
                            </div>
                        </div>
                    </div>
                    
                    <div class="col-md-6">
                        <div class="card section-card" data-section="delivery">
                            <div class="card-body text-center">
                                <i class="section-icon fas fa-truck"></i>
                                <h5 class="card-title">طلبات التوصيل</h5>
                                <p class="card-text">إدارة طلبات التوصيل للعملاء</p>
                            </div>
                        </div>
                    </div>
                    
                    <div class="col-md-6">
                        <div class="card section-card" data-section="wholesale">
                            <div class="card-body text-center">
                                <i class="section-icon fas fa-boxes"></i>
                                <h5 class="card-title">مبيعات الجملة</h5>
                                <p class="card-text">إدارة مبيعات الجملة</p>
                            </div>
                        </div>
                    </div>

                    <div class="col-md-6">
                        <div class="card section-card" data-section="returns">
                            <div class="card-body text-center">
                                <i class="section-icon fas fa-undo"></i>
                                <h5 class="card-title">الرواجع</h5>
                                <p class="card-text">إدارة المنتجات الراجعة</p>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="modal fade" id="loginModal" tabindex="-1">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header">
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                        <i class="fas fa-user-lock login-icon"></i>
                        <h5 class="modal-title">تسجيل الدخول</h5>
                    </div>
                    <form method="POST" action="" id="loginForm">
                        <div class="modal-body">
                            <input type="hidden" name="section" id="sectionInput">
                            <div id="selectedSection" class="selected-section mb-3">
                                <i class="fas fa-info-circle"></i>
                                <span>القسم المختار: </span>
                                <span id="sectionName"></span>
                            </div>
                            
                            <div class="mb-3">
                                <label class="form-label">كلمة المرور</label>
                                <div class="input-group">
                                    <input type="password" name="password" class="form-control" required autocomplete="current-password">
                                    <button class="btn btn-outline-secondary" type="button" id="togglePassword">
                                        <i class="fas fa-eye"></i>
                                    </button>
                                </div>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="submit" class="btn btn-primary w-100" id="loginButton">
                                <i class="fas fa-sign-in-alt me-2"></i>
                                دخول
                            </button>

                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="assets/js/main.js"></script>

</body>
</html>