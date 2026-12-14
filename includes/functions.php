<?php
/**
 * الدوال المساعدة العامة - نظام إنجاز
 */

// ─────────────────────────────────────────────────────────────────
// الروابط والمسارات
// ─────────────────────────────────────────────────────────────────

function getBaseUrl(): string {
    $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host     = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $script   = dirname($_SERVER['SCRIPT_NAME'] ?? '');
    // تصحيح: إزالة المسارات الداخلية
    $parts    = explode('/', trim($script, '/'));
    // نرجع لجذر المشروع
    $base = '';
    $dir  = dirname($_SERVER['PHP_SELF'] ?? '');
    // نستخدم الـ ROOT_PATH
    if (defined('ROOT_PATH')) {
        $docRoot   = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
        $rootPath  = realpath(ROOT_PATH);
        if ($docRoot && $rootPath) {
            $rel  = str_replace('\\', '/', substr($rootPath, strlen($docRoot)));
            $base = rtrim($rel, '/');
        }
    }
    return $protocol . '://' . $host . $base;
}

function url(string $path = ''): string {
    return getBaseUrl() . '/' . ltrim($path, '/');
}

function redirect(string $path): void {
    header('Location: ' . url($path));
    exit;
}

// ─────────────────────────────────────────────────────────────────
// الدول والعملات
// ─────────────────────────────────────────────────────────────────

/**
 * قائمة الدول المدعومة في النظام
 */
function getSupportedCountries(): array {
    return [
        'EG' => ['name' => 'مصر', 'flag' => '🇪🇬', 'code' => '+20', 'currency' => 'EGP', 'currency_label' => 'جنيه'],
        'SA' => ['name' => 'السعودية', 'flag' => '🇸🇦', 'code' => '+966', 'currency' => 'SAR', 'currency_label' => 'ريال'],
        'OM' => ['name' => 'سلطنة عمان', 'flag' => '🇴🇲', 'code' => '+968', 'currency' => 'OMR', 'currency_label' => 'ريال عماني'],
        'SD' => ['name' => 'السودان', 'flag' => '🇸🇩', 'code' => '+249', 'currency' => 'SDG', 'currency_label' => 'جنيه سوداني'],
        'ID' => ['name' => 'إندونيسيا', 'flag' => '🇮🇩', 'code' => '+62', 'currency' => 'IDR', 'currency_label' => 'روبية / أخرى'],
        'AE' => ['name' => 'الإمارات', 'flag' => '🇦🇪', 'code' => '+971', 'currency' => 'AED', 'currency_label' => 'درهم'],
        'KW' => ['name' => 'الكويت', 'flag' => '🇰🇼', 'code' => '+965', 'currency' => 'KWD', 'currency_label' => 'دينار كويتي'],
        'QA' => ['name' => 'قطر', 'flag' => '🇶🇦', 'code' => '+974', 'currency' => 'QAR', 'currency_label' => 'ريال قطري'],
        'BH' => ['name' => 'البحرين', 'flag' => '🇧🇭', 'code' => '+973', 'currency' => 'BHD', 'currency_label' => 'دينار بحريني'],
        'OTHER' => ['name' => 'دولة أخرى', 'flag' => '🌐', 'code' => '', 'currency' => 'USD', 'currency_label' => 'دولار / أخرى'],
    ];
}

/**
 * رسم علم الدولة بجودة عالية كـ SVG لضمان ظهوره كعلم ملون على جميع الأجهزة والأنظمة (بما فيها Windows)
 */
function getCountryFlagSvg(?string $countryCode, int $width = 22, int $height = 16): string {
    $code = strtoupper(trim($countryCode ?? 'EG'));
    $w = (int)$width;
    $h = (int)$height;
    
    switch ($code) {
        case 'EG':
            return sprintf('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 640 480" width="%d" height="%d" style="border-radius:3px;box-shadow:0 1px 3px rgba(0,0,0,0.18);vertical-align:middle;display:inline-block;"><rect width="640" height="160" fill="#ce1126"/><rect y="160" width="640" height="160" fill="#ffffff"/><rect y="320" width="640" height="160" fill="#000000"/><path d="M320 200c-7 0-14 8-14 20 0 16 14 30 14 30s14-14 14-30c0-12-7-20-14-20z" fill="#c09300"/><circle cx="320" cy="225" r="5" fill="#ffffff"/></svg>', $w, $h);
        case 'SA':
            return sprintf('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 640 480" width="%d" height="%d" style="border-radius:3px;box-shadow:0 1px 3px rgba(0,0,0,0.18);vertical-align:middle;display:inline-block;"><rect width="640" height="480" fill="#006c35"/><path d="M160 320h320v14H160z" fill="#ffffff"/><polygon points="160,327 195,312 195,342" fill="#ffffff"/><circle cx="450" cy="327" r="10" fill="#ffffff"/><text x="320" y="235" font-family="Arial, sans-serif" font-size="62" font-weight="900" fill="#ffffff" text-anchor="middle" letter-spacing="4">لا إله إلا الله</text></svg>', $w, $h);
        case 'AE':
            return sprintf('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 640 480" width="%d" height="%d" style="border-radius:3px;box-shadow:0 1px 3px rgba(0,0,0,0.18);vertical-align:middle;display:inline-block;"><rect width="640" height="160" fill="#00732f"/><rect y="160" width="640" height="160" fill="#ffffff"/><rect y="320" width="640" height="160" fill="#000000"/><rect width="180" height="480" fill="#ff0000"/></svg>', $w, $h);
        case 'KW':
            return sprintf('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 640 480" width="%d" height="%d" style="border-radius:3px;box-shadow:0 1px 3px rgba(0,0,0,0.18);vertical-align:middle;display:inline-block;"><rect width="640" height="160" fill="#007a3d"/><rect y="160" width="640" height="160" fill="#ffffff"/><rect y="320" width="640" height="160" fill="#ce1126"/><polygon points="0,0 200,160 200,320 0,480" fill="#000000"/></svg>', $w, $h);
        case 'QA':
            return sprintf('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 640 480" width="%d" height="%d" style="border-radius:3px;box-shadow:0 1px 3px rgba(0,0,0,0.18);vertical-align:middle;display:inline-block;"><rect width="640" height="480" fill="#8d1b3d"/><polygon points="0,0 200,0 240,27 200,53 240,80 200,107 240,133 200,160 240,187 200,213 240,240 200,267 240,293 200,320 240,347 200,373 240,400 200,427 240,453 200,480 0,480" fill="#ffffff"/></svg>', $w, $h);
        case 'OM':
            return sprintf('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 640 480" width="%d" height="%d" style="border-radius:3px;box-shadow:0 1px 3px rgba(0,0,0,0.18);vertical-align:middle;display:inline-block;"><rect width="640" height="160" fill="#ffffff"/><rect y="160" width="640" height="160" fill="#db161e"/><rect y="320" width="640" height="160" fill="#008000"/><rect width="180" height="480" fill="#db161e"/><circle cx="90" cy="80" r="22" fill="#ffffff" opacity="0.9"/></svg>', $w, $h);
        case 'BH':
            return sprintf('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 640 480" width="%d" height="%d" style="border-radius:3px;box-shadow:0 1px 3px rgba(0,0,0,0.18);vertical-align:middle;display:inline-block;"><rect width="640" height="480" fill="#ce1126"/><polygon points="0,0 180,0 240,48 180,96 240,144 180,192 240,240 180,288 240,336 180,384 240,432 180,480 0,480" fill="#ffffff"/></svg>', $w, $h);
        case 'SD':
            return sprintf('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 640 480" width="%d" height="%d" style="border-radius:3px;box-shadow:0 1px 3px rgba(0,0,0,0.18);vertical-align:middle;display:inline-block;"><rect width="640" height="160" fill="#d21034"/><rect y="160" width="640" height="160" fill="#ffffff"/><rect y="320" width="640" height="160" fill="#000000"/><polygon points="0,0 220,240 0,480" fill="#007229"/></svg>', $w, $h);
        case 'ID':
            return sprintf('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 640 480" width="%d" height="%d" style="border-radius:3px;box-shadow:0 1px 3px rgba(0,0,0,0.18);vertical-align:middle;display:inline-block;"><rect width="640" height="240" fill="#ce1126"/><rect y="240" width="640" height="240" fill="#ffffff"/></svg>', $w, $h);
        default:
            return sprintf('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 640 480" width="%d" height="%d" style="border-radius:3px;box-shadow:0 1px 3px rgba(0,0,0,0.18);vertical-align:middle;display:inline-block;"><rect width="640" height="480" fill="#2563eb"/><circle cx="320" cy="240" r="160" fill="none" stroke="#ffffff" stroke-width="20"/><ellipse cx="320" cy="240" rx="90" ry="160" fill="none" stroke="#ffffff" stroke-width="16"/><line x1="160" y1="240" x2="480" y2="240" stroke="#ffffff" stroke-width="18"/><line x1="190" y1="160" x2="450" y2="160" stroke="#ffffff" stroke-width="14"/><line x1="190" y1="320" x2="450" y2="320" stroke="#ffffff" stroke-width="14"/></svg>', $w, $h);
    }
}

/**
 * جلب معلومات دولة معينة
 */
function getCountryInfo(?string $countryCode): array {
    $code = strtoupper(trim($countryCode ?? 'EG'));
    $countries = getSupportedCountries();
    $info = $countries[$code] ?? $countries['OTHER'];
    $info['svg'] = getCountryFlagSvg($code, 22, 16);
    return $info;
}

/**
 * عرض علم أو رمز الدولة كـ HTML أنيق
 */
function getCountryFlagBadge(?string $countryCode, bool $withName = false, string $customStyle = '', int $flagWidth = 22, int $flagHeight = 16): string {
    $info = getCountryInfo($countryCode);
    $code = strtoupper(trim($countryCode ?? 'EG'));
    $svg = getCountryFlagSvg($code, $flagWidth, $flagHeight);
    
    if ($withName) {
        return '<span class="country-badge" style="display:inline-flex;align-items:center;gap:6px;padding:3px 8px;border-radius:6px;background:rgba(36,86,164,0.06);font-size:12px;font-weight:600;color:var(--text-primary);' . $customStyle . '" title="' . e($info['name']) . '">'
             . $svg
             . '<span>' . e($info['name']) . '</span>'
             . '</span>';
    }
    return '<span class="country-flag-icon" style="display:inline-flex;align-items:center;justify-content:center;line-height:1;' . $customStyle . '" title="' . e($info['name']) . '">' . $svg . '</span>';
}

/**
 * قائمة العملات المدعومة
 */
function getSupportedCurrencies(): array {
    return [
        'EGP' => ['label' => 'جنيه مصري (EGP)', 'symbol' => 'ج.م', 'name' => 'جنيه'],
        'SAR' => ['label' => 'ريال سعودي (SAR)', 'symbol' => 'ر.س', 'name' => 'ريال'],
        'AED' => ['label' => 'درهم إماراتي (AED)', 'symbol' => 'د.إ', 'name' => 'درهم'],
        'USD' => ['label' => 'دولار أمريكي (USD)', 'symbol' => '$', 'name' => 'دولار'],
        'KWD' => ['label' => 'دينار كويتي (KWD)', 'symbol' => 'د.ك', 'name' => 'دينار كويتي'],
        'QAR' => ['label' => 'ريال قطري (QAR)', 'symbol' => 'ر.ق', 'name' => 'ريال قطري'],
        'OMR' => ['label' => 'ريال عماني (OMR)', 'symbol' => 'ر.ع', 'name' => 'ريال عماني'],
        'BHD' => ['label' => 'دينار بحريني (BHD)', 'symbol' => 'د.ب', 'name' => 'دينار بحريني'],
    ];
}

/**
 * تنسيق سعر الباقة لعرض العملة الأصلية والمقابل بالجنيه المصري
 */
function formatPlanPrice(float $egpPrice, ?string $currency = 'EGP', ?float $originalPrice = null): string {
    $curr = strtoupper(trim($currency ?? 'EGP'));
    $currencies = getSupportedCurrencies();
    $currInfo = $currencies[$curr] ?? ['symbol' => $curr, 'name' => $curr];
    
    if ($curr !== 'EGP' && $originalPrice !== null && $originalPrice > 0) {
        return number_format($originalPrice, 2) . ' ' . $currInfo['symbol'] . ' <span style="font-size:12px;opacity:0.8;font-weight:normal;">(يعادل ' . number_format($egpPrice, 2) . ' ج.م)</span>';
    }
    
    return formatMoney($egpPrice);
}

// ─────────────────────────────────────────────────────────────────
// تنسيق البيانات
// ─────────────────────────────────────────────────────────────────

/**
 * تنسيق المبلغ المالي
 */
function formatMoney(float $amount, string $currency = null): string {
    if ($currency === null) {
        $currency = getSetting('currency', 'جنيه');
    }
    return number_format($amount, 2) . ' ' . $currency;
}

function formatDate(?string $date, string $format = 'd/m/Y'): string {
    if (empty($date) || $date === '0000-00-00') return '—';
    return date('d/m/Y', strtotime($date));
}

/**
 * تنسيق التاريخ والوقت
 */
function formatDateTime(string $datetime): string {
    if (empty($datetime)) return '—';
    return date('d/m/Y h:i A', strtotime($datetime));
}

/**
 * الفرق بين تاريخين بالأيام
 */
function daysDiff(string $date1, string $date2 = 'today'): int {
    $d1 = new DateTime($date1);
    $d2 = new DateTime($date2);
    return (int)$d1->diff($d2)->days * ($d1 < $d2 ? -1 : 1);
}

// ─────────────────────────────────────────────────────────────────
// الاشتراكات والحالات
// ─────────────────────────────────────────────────────────────────

/**
 * حالة الاشتراك كـ badge HTML
 */
function subscriptionStatusBadge(string $status, ?string $endDate = ''): string {
    $warningDays = (int)getSetting('renewal_warning_days', '60');
    // تحقق من الاقتراب من الانتهاء
    if ($status === 'active' && !empty($endDate)) {
        $daysLeft = daysDiff($endDate, 'today');
        if ($daysLeft >= 0 && $daysLeft <= $warningDays) {
            return '<span class="badge badge-warning">ينتهي قريباً (' . $daysLeft . ' يوم)</span>';
        }
        if ($daysLeft < 0) {
            return '<span class="badge badge-danger">منتهي</span>';
        }
    }
    $map = [
        'active'    => '<span class="badge badge-success">نشط</span>',
        'expired'   => '<span class="badge badge-danger">منتهي</span>',
        'cancelled' => '<span class="badge badge-secondary">ملغي</span>',
        'pending'   => '<span class="badge badge-warning">معلّق</span>',
    ];
    return $map[$status] ?? '<span class="badge badge-secondary">' . e($status) . '</span>';
}

/**
 * حالة الفاتورة كـ badge HTML
 */
function invoiceStatusBadge(string $status): string {
    $map = [
        'draft'     => '<span class="badge badge-secondary">مسودة</span>',
        'sent'      => '<span class="badge badge-info">مُرسلة</span>',
        'paid'      => '<span class="badge badge-success">مسددة</span>',
        'partial'   => '<span class="badge badge-warning">مدفوعة جزئياً</span>',
        'cancelled' => '<span class="badge badge-danger">ملغاة</span>',
    ];
    return $map[$status] ?? '';
}

/**
 * طريقة الدفع بالعربي
 */
function paymentMethodLabel(string $method): string {
    $map = [
        'cash'     => 'كاش',
        'transfer' => 'تحويل بنكي',
        'check'    => 'شيك',
        'other'    => 'أخرى',
    ];
    return $map[$method] ?? $method;
}

// ─────────────────────────────────────────────────────────────────
// الأمان والتنظيف
// ─────────────────────────────────────────────────────────────────

/**
 * تنظيف النص للعرض الآمن (يمنع XSS)
 */
function e(mixed $value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

/**
 * تنظيف المدخلات النصية
 */
function clean(string $input): string {
    return trim(strip_tags($input));
}

/**
 * CSRF Token
 */
function csrfToken(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrfField(): string {
    return '<input type="hidden" name="csrf_token" value="' . csrfToken() . '">';
}

function verifyCsrf(): bool {
    $token = $_POST['csrf_token'] ?? '';
    return hash_equals(csrfToken(), $token);
}

// ─────────────────────────────────────────────────────────────────
// الإشعارات (Flash Messages)
// ─────────────────────────────────────────────────────────────────

function setFlash(string $type, string $message): void {
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
}

function getFlash(): ?array {
    if (!empty($_SESSION['flash'])) {
        $flash = $_SESSION['flash'];
        unset($_SESSION['flash']);
        return $flash;
    }
    return null;
}

function renderFlash(): string {
    $flash = getFlash();
    if (!$flash) return '';
    $icon = match($flash['type']) {
        'success' => 'check-circle',
        'error'   => 'times-circle',
        'warning' => 'exclamation-triangle',
        default   => 'info-circle',
    };
    return '<div class="alert alert-' . e($flash['type']) . '">
        <i class="fas fa-' . $icon . '"></i>
        ' . e($flash['message']) . '
    </div>';
}

// ─────────────────────────────────────────────────────────────────
// مساعدات قاعدة البيانات
// ─────────────────────────────────────────────────────────────────

/**
 * رقم الفاتورة التالي
 */
function getNextInvoiceNumber(): string {
    $db      = getDB();
    $prefix  = getSetting('invoice_prefix', 'INV');
    $counter = (int)getSetting('invoice_counter', '1');
    // تحديث العداد
    $db->prepare("UPDATE `settings` SET `value` = ? WHERE `key` = 'invoice_counter'")
       ->execute([$counter + 1]);
    return $prefix . '-' . str_pad($counter, 4, '0', STR_PAD_LEFT);
}

/**
 * ملخص حساب عميل معين
 */
function getClientSummary(int $clientId): array {
    $db = getDB();

    // إجمالي الاشتراكات
    $stmt = $db->prepare("
        SELECT COALESCE(SUM(price), 0) as total_subscriptions
        FROM client_subscriptions
        WHERE client_id = ? AND status != 'cancelled'
    ");
    $stmt->execute([$clientId]);
    $totalSubs = (float)$stmt->fetchColumn();

    // إجمالي المدفوعات
    $stmt = $db->prepare("
        SELECT COALESCE(SUM(amount), 0) as total_paid
        FROM payments
        WHERE client_id = ?
    ");
    $stmt->execute([$clientId]);
    $totalPaid = (float)$stmt->fetchColumn();

    return [
        'total'     => $totalSubs,
        'paid'      => $totalPaid,
        'remaining' => $totalSubs - $totalPaid,
    ];
}

/**
 * عدد الأيام المتبقية على انتهاء الاشتراك
 */
function daysUntilExpiry(string $endDate): int {
    $end   = new DateTime($endDate);
    $today = new DateTime('today');
    $diff  = $today->diff($end);
    return $diff->invert ? -$diff->days : $diff->days;
}

/**
 * فحص إذا كان الاشتراك ينتهي قريباً
 */
function isExpiringSoon(string $endDate): bool {
    $days = daysUntilExpiry($endDate);
    $warningDays = (int)getSetting('renewal_warning_days', '60');
    return $days >= 0 && $days <= $warningDays;
}

/**
 * Pagination helper
 */
function paginate(int $total, int $perPage, int $currentPage): array {
    $totalPages = max(1, (int)ceil($total / $perPage));
    $currentPage = max(1, min($currentPage, $totalPages));
    $offset = ($currentPage - 1) * $perPage;
    return [
        'total'        => $total,
        'per_page'     => $perPage,
        'current_page' => $currentPage,
        'total_pages'  => $totalPages,
        'offset'       => $offset,
        'has_prev'     => $currentPage > 1,
        'has_next'     => $currentPage < $totalPages,
    ];
}

/**
 * توحيد صيغة أرقام الهواتف لتتوافق مع نظام الواتساب الدولي
 */
function normalizeMobile(string $mobile): string {
    // إزالة أي رموز أو مسافات، والاحتفاظ بالأرقام فقط
    $mobile = preg_replace('/\D/', '', $mobile);
    
    // إزالة أصفار البداية المزدوجة (مثال: 00966 -> 966)
    if (str_starts_with($mobile, '00')) {
        $mobile = substr($mobile, 2);
    }
    
    // إذا كان الرقم يبدأ بصفر واحد
    if (str_starts_with($mobile, '0')) {
        // حالة مصر: يبدأ بـ 01 وطوله 11 رقم (مثال: 01028855779 -> 201028855779)
        if (strlen($mobile) === 11 && str_starts_with($mobile, '01')) {
            return '2' . $mobile;
        }
        // حالة السعودية: يبدأ بـ 05 وطوله 10 أرقام (مثال: 0598012129 -> 966598012129)
        if (strlen($mobile) === 10 && str_starts_with($mobile, '05')) {
            return '966' . substr($mobile, 1);
        }
    }
    
    return $mobile;
}

/**
 * إرسال بريد إلكتروني عبر SMTP باستخدام المقابس (Sockets) مع دعم متعدد المنافذ
 */
function sendSMTPMail(string $to, string $subject, string $htmlMessage): bool {
    try {
        $username = 'noreplay@enjaz.app';
        $password = 'Aa@01028855';

        $targets = [
            ['host' => 'mail.enjaz.app', 'port' => 465, 'ssl' => true],
            ['host' => '127.0.0.1',     'port' => 465, 'ssl' => true],
            ['host' => 'localhost',     'port' => 465, 'ssl' => true],
            ['host' => '127.0.0.1',     'port' => 25,  'ssl' => false],
            ['host' => '127.0.0.1',     'port' => 587, 'ssl' => false],
        ];

        $context = stream_context_create([
            'ssl' => [
                'verify_peer' => false,
                'verify_peer_name' => false,
                'allow_self_signed' => true,
            ]
        ]);

        $socket = null;
        foreach ($targets as $t) {
            $prefix = $t['ssl'] ? 'ssl://' : 'tcp://';
            $errno = 0;
            $errstr = '';
            $s = @stream_socket_client($prefix . $t['host'] . ':' . $t['port'], $errno, $errstr, 4, STREAM_CLIENT_CONNECT, $context);
            if ($s) {
                $socket = $s;
                break;
            }
        }

        $encodedAppName = "=?UTF-8?B?" . base64_encode(APP_NAME) . "?=";
        $encodedSubject = "=?UTF-8?B?" . base64_encode($subject) . "?=";
        $base64Html     = chunk_split(base64_encode($htmlMessage), 76, "\r\n");

        if (!$socket) {
            $headers  = "From: {$encodedAppName} <{$username}>\r\n";
            $headers .= "Reply-To: <{$username}>\r\n";
            $headers .= "MIME-Version: 1.0\r\n";
            $headers .= "Content-Type: text/html; charset=UTF-8\r\n";
            $headers .= "Content-Transfer-Encoding: base64\r\n";
            return @mail($to, $encodedSubject, $base64Html, $headers, "-f " . escapeshellarg($username));
        }

        stream_set_timeout($socket, 8);

        $readResponse = function($socket) {
            $data = '';
            while (!feof($socket)) {
                $str = fgets($socket, 515);
                if ($str === false) break;
                $data .= $str;
                $meta = stream_get_meta_data($socket);
                if (!empty($meta['timed_out'])) break;
                if (substr($str, 3, 1) === ' ') break;
            }
            return $data;
        };

        $readResponse($socket); // Greeting

        @fwrite($socket, "EHLO enjaz.app\r\n");
        $readResponse($socket);

        @fwrite($socket, "AUTH LOGIN\r\n");
        $readResponse($socket);

        @fwrite($socket, base64_encode($username) . "\r\n");
        $readResponse($socket);

        @fwrite($socket, base64_encode($password) . "\r\n");
        $authRes = $readResponse($socket);
        if (strpos($authRes, '235') === false) {
            fclose($socket);
            return false;
        }

        @fwrite($socket, "MAIL FROM:<" . $username . ">\r\n");
        $readResponse($socket);

        @fwrite($socket, "RCPT TO:<" . $to . ">\r\n");
        $readResponse($socket);

        @fwrite($socket, "DATA\r\n");
        $readResponse($socket);

        $headers  = "From: {$encodedAppName} <{$username}>\r\n";
        $headers .= "To: <{$to}>\r\n";
        $headers .= "Reply-To: <{$username}>\r\n";
        $headers .= "Subject: {$encodedSubject}\r\n";
        $headers .= "MIME-Version: 1.0\r\n";
        $headers .= "Content-Type: text/html; charset=UTF-8\r\n";
        $headers .= "Content-Transfer-Encoding: base64\r\n";
        $headers .= "Date: " . date('r') . "\r\n";

        @fwrite($socket, $headers . "\r\n" . $base64Html . "\r\n.\r\n");
        $res = $readResponse($socket);

        @fwrite($socket, "QUIT\r\n");
        fclose($socket);

        return strpos($res, '250') !== false;
    } catch (\Throwable $e) {
        error_log('[SMTP Error] ' . $e->getMessage());
        return false;
    }
}

/**
 * إرسال بريد إلكتروني مع مرفق عبر SMTP المقابس أو mail()
 */
function sendSMTPMailWithAttachment(string $to, string $subject, string $htmlMessage, string $attachmentContent, string $attachmentFilename): bool {
    global $lastMailLog;
    $lastMailLog = [];

    try {
        $username = 'noreplay@enjaz.app';
        $password = 'Aa@01028855';

        $boundary = "==Multipart_Boundary_x" . md5(time() . uniqid()) . "x";

        $encodedAppName = "=?UTF-8?B?" . base64_encode(APP_NAME) . "?=";
        $encodedSubject = "=?UTF-8?B?" . base64_encode($subject) . "?=";

        $headers  = "From: {$encodedAppName} <{$username}>\r\n";
        $headers .= "To: <{$to}>\r\n";
        $headers .= "Reply-To: <{$username}>\r\n";
        $headers .= "Subject: {$encodedSubject}\r\n";
        $headers .= "MIME-Version: 1.0\r\n";
        $headers .= "Content-Type: multipart/mixed; boundary=\"{$boundary}\"\r\n";
        $headers .= "Date: " . date('r') . "\r\n";

        $body  = "--{$boundary}\r\n";
        $body .= "Content-Type: text/html; charset=UTF-8\r\n";
        $body .= "Content-Transfer-Encoding: base64\r\n\r\n";
        $body .= chunk_split(base64_encode($htmlMessage), 76, "\r\n") . "\r\n";

        $body .= "--{$boundary}\r\n";
        $body .= "Content-Type: text/csv; charset=UTF-8; name=\"{$attachmentFilename}\"\r\n";
        $body .= "Content-Transfer-Encoding: base64\r\n";
        $body .= "Content-Disposition: attachment; filename=\"{$attachmentFilename}\"\r\n\r\n";
        $body .= chunk_split(base64_encode($attachmentContent), 76, "\r\n") . "\r\n";
        $body .= "--{$boundary}--\r\n";

        $fallbackNative = function() use ($to, $encodedSubject, $body, $username, $boundary, $encodedAppName) {
            $nativeHeaders  = "From: {$encodedAppName} <{$username}>\r\n";
            $nativeHeaders .= "Reply-To: <{$username}>\r\n";
            $nativeHeaders .= "MIME-Version: 1.0\r\n";
            $nativeHeaders .= "Content-Type: multipart/mixed; boundary=\"{$boundary}\"\r\n";
            $nativeHeaders .= "X-Mailer: PHP/" . phpversion() . "\r\n";
            return @mail($to, $encodedSubject, $body, $nativeHeaders, "-f " . escapeshellarg($username));
        };

        $targets = [
            ['host' => 'mail.enjaz.app', 'port' => 465, 'ssl' => true],
            ['host' => '127.0.0.1',     'port' => 465, 'ssl' => true],
            ['host' => 'localhost',     'port' => 465, 'ssl' => true],
            ['host' => '127.0.0.1',     'port' => 25,  'ssl' => false],
            ['host' => '127.0.0.1',     'port' => 587, 'ssl' => false],
        ];

        $context = stream_context_create([
            'ssl' => [
                'verify_peer' => false,
                'verify_peer_name' => false,
                'allow_self_signed' => true,
            ]
        ]);

        $socket = null;
        $activeTarget = null;
        foreach ($targets as $t) {
            $prefix = $t['ssl'] ? 'ssl://' : 'tcp://';
            $errno = 0;
            $errstr = '';
            $s = @stream_socket_client($prefix . $t['host'] . ':' . $t['port'], $errno, $errstr, 4, STREAM_CLIENT_CONNECT, $context);
            if ($s) {
                $socket = $s;
                $activeTarget = $t;
                $lastMailLog[] = "Connected to {$prefix}{$t['host']}:{$t['port']}";
                break;
            } else {
                $lastMailLog[] = "Failed {$prefix}{$t['host']}:{$t['port']} ($errno - $errstr)";
            }
        }

        if (!$socket) {
            $lastMailLog[] = "All socket connections failed, trying native mail()";
            return $fallbackNative();
        }

        stream_set_timeout($socket, 10);

        $readResponse = function($socket) {
            $data = '';
            while (!feof($socket)) {
                $str = fgets($socket, 515);
                if ($str === false) break;
                $data .= $str;
                $meta = stream_get_meta_data($socket);
                if (!empty($meta['timed_out'])) break;
                if (substr($str, 3, 1) === ' ') break;
            }
            return $data;
        };

        $writeAll = function($socket, $data) {
            $len = strlen($data);
            $written = 0;
            while ($written < $len) {
                $n = @fwrite($socket, substr($data, $written, 8192));
                if ($n === false || $n === 0) return false;
                $written += $n;
            }
            return true;
        };

        $res220 = $readResponse($socket);
        if (strpos($res220, '220') === false) {
            fclose($socket);
            $lastMailLog[] = "Initial banner missing 220: " . trim($res220);
            return $fallbackNative();
        }

        @fwrite($socket, "EHLO enjaz.app\r\n");
        $readResponse($socket);

        @fwrite($socket, "AUTH LOGIN\r\n");
        $readResponse($socket);

        @fwrite($socket, base64_encode($username) . "\r\n");
        $readResponse($socket);

        @fwrite($socket, base64_encode($password) . "\r\n");
        $authRes = $readResponse($socket);

        if (strpos($authRes, '235') === false) {
            fclose($socket);
            $lastMailLog[] = "AUTH failed: " . trim($authRes);
            return $fallbackNative();
        }

        @fwrite($socket, "MAIL FROM:<" . $username . ">\r\n");
        $readResponse($socket);

        @fwrite($socket, "RCPT TO:<" . $to . ">\r\n");
        $readResponse($socket);

        @fwrite($socket, "DATA\r\n");
        $dataRes = $readResponse($socket);
        if (strpos($dataRes, '354') === false) {
            fclose($socket);
            $lastMailLog[] = "DATA rejected: " . trim($dataRes);
            return $fallbackNative();
        }

        $fullPayload = $headers . "\r\n" . $body . "\r\n.\r\n";
        if (!$writeAll($socket, $fullPayload)) {
            fclose($socket);
            $lastMailLog[] = "Payload write failed";
            return $fallbackNative();
        }

        $res = $readResponse($socket);
        @fwrite($socket, "QUIT\r\n");
        fclose($socket);

        $lastMailLog[] = "Server response: " . trim($res);

        if (strpos($res, '250') !== false) {
            return true;
        }

        return $fallbackNative();
    } catch (\Throwable $e) {
        error_log('[SMTP Error] ' . $e->getMessage());
        $lastMailLog[] = "Exception: " . $e->getMessage();
        return false;
    }
}

/**
 * الحصول على رابط الصفحة الرئيسية الافتراضية للنظام بناءً على الإعدادات
 */
function getDefaultHomePage($depth = 0) {
    $page = getSetting('default_home_page', 'dashboard.php');
    $valid = [
        'dashboard.php',
        'clients/index.php',
        'reports/renewals.php',
        'reports/services-stats.php',
        'reports/financial-hub.php'
    ];
    if (!in_array($page, $valid, true)) {
        $page = 'dashboard.php';
    }
    $prefix = $depth > 0 ? str_repeat('../', $depth) : '';
    return $prefix . $page;
}

/**
 * صياغة عبارة الأيام المتبقية أو المنتهية لإشعارات التجديد
 */
function formatRenewalDaysPhrase(int $daysCount): string {
    if ($daysCount > 10) {
        return " (متبقي {$daysCount} يوماً)";
    }
    if ($daysCount >= 8 && $daysCount <= 10) {
        return " (متبقي {$daysCount} أيام)";
    }
    if ($daysCount >= 3 && $daysCount <= 7) {
        return " (متبقي {$daysCount} أيام فقط ⚠️)";
    }
    if ($daysCount === 2) {
        return " (متبقي يومان فقط ⚠️)";
    }
    if ($daysCount === 1) {
        return " (متبقي يوم واحد فقط - ينتهي غداً ⚠️)";
    }
    if ($daysCount === 0) {
        return " (ينتهي اليوم ⚠️)";
    }

    $abs = abs($daysCount);
    if ($abs === 1) {
        $unit = 'يوم';
    } elseif ($abs === 2) {
        $unit = 'يومين';
    } elseif ($abs <= 10) {
        $unit = 'أيام';
    } else {
        $unit = 'يوماً';
    }
    return " (منتهي منذ {$abs} {$unit} ⚠️)";
}

/**
 * تحديث عبارة الأيام المتبقية داخل نص رسالة تجديد معتمدة مع الحفاظ على كافة التفاصيل والأسعار المعدلة
 */
function updateRenewalMessageDaysPhrase(string $message, int $daysCount): string {
    $newPhrase = formatRenewalDaysPhrase($daysCount);
    $updated = preg_replace('/\s*\((?:متبقي|ينتهي|منتهي)[^)]*\)/u', $newPhrase, $message, 1, $count);
    if ($count > 0 && $updated !== null) {
        return $updated;
    }

    $fallback = preg_replace('/((?:والمقرر\s*)?بتاريخ\s*\*?[0-9]{1,4}[\/\-][0-9]{1,2}[\/\-][0-9]{1,4}\*?)/u', '$1' . $newPhrase, $message, 1);
    return $fallback ?? $message;
}

/**
 * تسمية مرحلة إشعار التجديد للعرض في واجهة مركز التجديدات والتنبيهات
 */
function formatRenewalStageLabel(int $stage): string {
    if ($stage === 0) {
        return 'يوم الانتهاء (0 يوم)';
    }
    if ($stage === 1) {
        return 'متبقي يوم واحد (يومي)';
    }
    if ($stage === 2) {
        return 'متبقي يومان (يومي)';
    }
    if ($stage >= 3 && $stage <= 7) {
        return "مرحلة {$stage} أيام (يومي)";
    }
    return "مرحلة {$stage} يوم";
}

/**
 * توليد نص رسالة تجديد الواتساب المخصصة والذكية للعميل
 * - تمييز العملة تلقائياً (جنيه مصري / ريال سعودي)
 * - صياغة راقية موحدة للباقات (باقة 5 جيجا، باقة 10 جيجا...)
 * - تثبيت أسعار تجديد الدومين: 1,350 جنيه للمصري، 86 ريال للسعودي
 * - التحقق من حجز الدومين: العميل الذي ليس لديه حجز دومين مع إنجاز لا يُضاف له سطر الدومين نهائياً
 */
function buildRenewalWhatsappMessage(array $client, array $subscriptions, ?string $companyName = null, ?int $stage = null): array {
    if ($companyName === null) {
        $companyName = getSetting('company_name', APP_NAME);
    }

    // 1. تحديد عملة العميل: الاعتماد التام على عملة الخدمة والاشتراك الفعلي (EGP أو SAR)
    $isSAR = false;
    foreach ($subscriptions as $sub) {
        $curr = strtoupper(trim($sub['currency'] ?? ''));
        // إذا كان الاشتراك مسجل بعملة SAR صراحة
        if ($curr === 'SAR') {
            $isSAR = true;
            break;
        }
    }

    $currencyCode  = $isSAR ? 'SAR' : 'EGP';
    $unitLabel     = $isSAR ? 'ريال' : 'جنيه';
    $totalCurrency = $isSAR ? 'ريال سعودي' : 'جنيه مصري';

    // 2. فرز اشتراكات الدومين والخدمات الأخرى وتحديد أقرب تاريخ استحقاق
    $domainSubs   = [];
    $otherSubs    = [];
    $earliestDate = null;

    foreach ($subscriptions as $sub) {
        $endDate = $sub['end_date'] ?? null;
        if ($endDate && $endDate !== '0000-00-00') {
            if ($earliestDate === null || strtotime($endDate) < strtotime($earliestDate)) {
                $earliestDate = $endDate;
            }
        }

        $sName = mb_strtolower(trim($sub['service_name'] ?? ''));
        $pName = mb_strtolower(trim($sub['plan_name'] ?? ''));
        $sid   = (int)($sub['service_id'] ?? 0);

        $isDomain = ($sid === 2 || mb_strpos($sName, 'دومين') !== false || mb_strpos($sName, 'domain') !== false);

        if ($isDomain) {
            $domainSubs[] = $sub;
        } else {
            $otherSubs[] = $sub;
        }
    }

    $formattedDate = $earliestDate ? formatDate($earliestDate) : date('d/m/Y');

    // 3. تحديد نطاق الموقع (الدومين) الخاص بالعميل / الشركة
    $targetDomain = trim($client['domain'] ?? $client['client_domain'] ?? '');
    if (empty($targetDomain)) {
        foreach ($domainSubs as $dSub) {
            $p = trim($dSub['plan_name'] ?? '');
            if (!empty($p) && $p !== 'دومين' && strpos($p, '.') !== false) {
                $targetDomain = $p;
                break;
            }
        }
    }

    // 4. بناء بنود الخدمات وحساب الإجمالي
    $serviceLines   = [];
    $totalAmount    = 0.0;
    $itemsBreakdown = [];

    // أ) بنود الدومين
    if (!empty($domainSubs)) {
        $domainFixedPrice = $isSAR ? (float)getSetting('renewal_domain_price_sar', '86') : (float)getSetting('renewal_domain_price_egp', '1350');
        $domainCount = count($domainSubs);

        foreach ($domainSubs as $idx => $dSub) {
            $domainName = (!empty($dSub['plan_name']) && $dSub['plan_name'] !== 'دومين') ? trim($dSub['plan_name']) : $targetDomain;
            $domLabel   = $domainName ? " ({$domainName})" : "";
            $subTitle   = "🌐 *حجز الدومين{$domLabel}:*";
            $line       = "{$subTitle} " . number_format($domainFixedPrice) . " {$unitLabel}";
            $serviceLines[] = $line;
            $totalAmount += $domainFixedPrice;
            $itemsBreakdown[] = [
                'type'  => 'domain',
                'title' => 'حجز الدومين' . $domLabel,
                'price' => $domainFixedPrice,
                'unit'  => $unitLabel,
                'line'  => $line
            ];
        }
    } else {
        // إذا لم يكن العميل مشتركاً في تجديد الدومين معنا، نوضح الدومين فقط للعلم ليعرف العميل لأي موقع يتبع التجديد
        if (!empty($targetDomain)) {
            $line = "🌐 *الدومين:* {$targetDomain}";
            $serviceLines[] = $line;
            $itemsBreakdown[] = [
                'type'  => 'domain_info',
                'title' => 'الدومين: ' . $targetDomain,
                'price' => 0,
                'unit'  => '',
                'line'  => $line
            ];
        }
    }

    // ب) بنود الاستضافة وبقية الخدمات
    foreach ($otherSubs as $sub) {
        $sName = trim($sub['service_name'] ?? '');
        $pName = trim($sub['plan_name'] ?? '');
        $sid   = (int)($sub['service_id'] ?? 0);

        $isEmail = ($sid === 1 || mb_strpos(mb_strtolower($sName), 'بريد') !== false || mb_strpos(mb_strtolower($sName), 'email') !== false || mb_strpos(mb_strtolower($sName), 'mail') !== false);

        if ($isEmail) {
            // استخراج السعة
            $capacity = null;
            if (preg_match('/(?:[Gg](\d+)|(\d+)\s*[Gg])/i', $pName, $matches)) {
                $capacity = !empty($matches[1]) ? $matches[1] : $matches[2];
            }

            $extra = '';
            if (stripos($pName, '3domain') !== false || stripos($pName, '3-domain') !== false) {
                $extra = ' (3 دومين)';
            } elseif (stripos($pName, 'offer') !== false || stripos($pName, 'عرض') !== false) {
                $extra = ' (عرض)';
            }

            if ($capacity) {
                $serviceTitle = "📧 *استضافة البريد الإلكتروني – باقة {$capacity} جيجا{$extra}:*";
            } else {
                $serviceTitle = "📧 *استضافة البريد الإلكتروني" . (!empty($pName) ? " – {$pName}" : "") . ":*";
            }

            // السعر
            $itemPrice = 0.0;
            if ($isSAR) {
                if ($pName === 'G5') $itemPrice = 190.0;
                elseif ($pName === 'G10') $itemPrice = 310.0;
                elseif ($pName === 'G20') $itemPrice = 600.0;
                elseif ($pName === 'G50') $itemPrice = 999.0;
                elseif (isset($sub['original_price']) && (float)$sub['original_price'] > 0) {
                    $itemPrice = (float)$sub['original_price'];
                } else {
                    $itemPrice = (float)$sub['price'];
                }
            } else {
                if (in_array($pName, ['01-1G-800EG', 'G1']) && (float)$sub['price'] <= 0) $itemPrice = 800.0;
                elseif (in_array($pName, ['02-5G-2000EG', 'G5']) && (float)$sub['price'] <= 0) $itemPrice = 2000.0;
                elseif (in_array($pName, ['03-10G-4000EG', 'G10']) && (float)$sub['price'] <= 0) $itemPrice = 4000.0;
                elseif (in_array($pName, ['04-20G-5000EG', 'G20']) && (float)$sub['price'] <= 0) $itemPrice = 5000.0;
                elseif ($pName === '06-20G-12000EG-3Domain' && (float)$sub['price'] <= 0) $itemPrice = 12000.0;
                else {
                    $itemPrice = (float)$sub['price'];
                }
            }

            $line = "{$serviceTitle} " . number_format($itemPrice) . " {$unitLabel}";
            $serviceLines[] = $line;
            $totalAmount += $itemPrice;
            $itemsBreakdown[] = [
                'type'  => 'email',
                'title' => $serviceTitle,
                'price' => $itemPrice,
                'unit'  => $unitLabel,
                'line'  => $line
            ];
        } else {
            // خدمات أخرى
            $serviceTitle = "💻 *{$sName}" . (!empty($pName) ? " – {$pName}" : "") . ":*";
            $itemPrice = ($isSAR && isset($sub['original_price']) && (float)$sub['original_price'] > 0) ? (float)$sub['original_price'] : (float)$sub['price'];
            $line = "{$serviceTitle} " . number_format($itemPrice) . " {$unitLabel}";
            $serviceLines[] = $line;
            $totalAmount += $itemPrice;
            $itemsBreakdown[] = [
                'type'  => 'other',
                'title' => $serviceTitle,
                'price' => $itemPrice,
                'unit'  => $unitLabel,
                'line'  => $line
            ];
        }
    }

    $servicesText = implode("\n", $serviceLines);
    $totalLine = "💰 *إجمالي مبلغ التجديد: " . number_format($totalAmount) . " {$totalCurrency}*";

    // صياغة الرسالة النهائية الاحترافية مع توضيح النطاق (الدومين) للعميل
    $domainNotice = !empty($targetDomain) ? " الخاصة بنطاق (*{$targetDomain}*)" : "";

    // جلب بيانات الدفع المخصصة للعملة التي يدفع بها العميل (سواء دفع بالجنيه أو بالريال)
    $paymentBlock = formatRenewalPaymentText($currencyCode);

    // تحديد الأيام المتبقية وصياغتها باللغة العربية بأسلوب ذكي وطبيعي
    $daysCount = $stage;
    if ($daysCount === null && $earliestDate) {
        try {
            $dToday = new DateTime(date('Y-m-d'));
            $dEnd   = new DateTime($earliestDate);
            $daysCount = (int)$dToday->diff($dEnd)->format('%r%a');
        } catch (\Throwable $e) {}
    }

    $daysPhrase = ($daysCount !== null) ? formatRenewalDaysPhrase((int)$daysCount) : '';

    $message = "*السلام عليكم ورحمة الله وبركاته* 🌷\n"
             . "عميلنا العزيز، يسعدنا خدمتكم دائمًا 💚\n\n"
             . "نود تذكيركم بقرب موعد التجديد السنوي لخدمات شركتكم، والمقرر بتاريخ *{$formattedDate}*{$daysPhrase}:\n\n"
             . "📋 تفاصيل التجديد:\n\n"
             . ($servicesText ? "{$servicesText}\n\n" : "")
             . "{$totalLine}\n\n"
             . "`نرجو إتمام التحويل قبل موعد الانتهاء لضمان استمرار الخدمة دون انقطاع، مع إرسال صورة التحويل بعد السداد.`\n\n"
             . ($paymentBlock ? "{$paymentBlock}\n\n" : "")
             . "شكرًا لثقتكم بنا، ونسعد دائمًا بخدمتكم 💚\n\n"
             . "`{$companyName}`";

    return [
        'message'          => $message,
        'due_date'         => $formattedDate,
        'currency'         => $currencyCode,
        'currency_label'   => $totalCurrency,
        'unit_label'       => $unitLabel,
        'total_amount'     => $totalAmount,
        'total_formatted'  => number_format($totalAmount) . " " . $totalCurrency,
        'has_domain'       => !empty($domainSubs),
        'domain'           => $targetDomain,
        'items'            => $itemsBreakdown,
        'service_lines'    => $serviceLines
    ];
}

/**
 * جلب قائمة حسابات وطرق الدفع المنظمة حسب العملة من الإعدادات
 */
function getRenewalPaymentAccounts(): array {
    $raw = getSetting('renewal_payment_accounts', '');
    if (!empty($raw)) {
        $decoded = json_decode($raw, true);
        if (is_array($decoded) && !empty($decoded)) {
            return $decoded;
        }
    }

    // القيم الافتراضية المعتمدة
    return [
        'EGP' => [
            'label'    => '🇪🇬 الجنيه المصري (EGP)',
            'header'   => 'بيانات التحويل (مصر):',
            'accounts' => [
                ['name' => 'انستا باي او فودافون كاش', 'details' => '01028855779', 'is_active' => 1]
            ]
        ],
        'SAR' => [
            'label'    => '🇸🇦 الريال السعودي (SAR)',
            'header'   => 'بيانات التحويل (السعودية):',
            'accounts' => [
                ['name' => 'الراجحي – رقم الحساب', 'details' => '077060010006088389454', 'is_active' => 1],
                ['name' => 'الراجحي – IBAN', 'details' => 'SA5980000866608018389454', 'is_active' => 1],
                ['name' => 'D360 – IBAN', 'details' => 'SA3036036036065660911461', 'is_active' => 1],
                ['name' => 'STC Pay', 'details' => '0567457572', 'is_active' => 1]
            ]
        ]
    ];
}

/**
 * تنسيق نص طرق الدفع المخصصة للعملة التي اشترك ويدفع بها العميل
 */
function formatRenewalPaymentText(string $currencyCode): string {
    $allAccounts = getRenewalPaymentAccounts();
    $curr = strtoupper(trim($currencyCode));

    // مطابقة العملة أولاً
    $group = $allAccounts[$curr] ?? null;

    // إذا لم تكن موجودة، التعيين الافتراضي بناءً على EGP أو SAR
    if (!$group) {
        $group = ($curr === 'SAR') ? ($allAccounts['SAR'] ?? null) : ($allAccounts['EGP'] ?? null);
    }

    if (!$group || empty($group['accounts'])) {
        return "";
    }

    $header = !empty($group['header']) ? $group['header'] : "بيانات التحويل:";
    $lines = ["💳 *{$header}*"];

    foreach ($group['accounts'] as $acc) {
        // فحص هل الحساب مفعّل (الافتراضي مفعّل ما لم يتم إيقافه صراحة)
        $isActive = isset($acc['is_active']) ? !empty($acc['is_active']) : true;
        if (!$isActive) {
            continue; // تخطي الحساب الموقّف
        }

        $name = trim($acc['name'] ?? '');
        $det  = trim($acc['details'] ?? '');
        if (!empty($name) && !empty($det)) {
            $lines[] = "• {$name}: {$det}";
        } elseif (!empty($name)) {
            $lines[] = "• {$name}";
        } elseif (!empty($det)) {
            $lines[] = "• {$det}";
        }
    }

    // إذا كانت جميع الحسابات موقوفة
    if (count($lines) === 1) {
        return "";
    }

    return implode("\n", $lines);
}

