<?php
/**
 * includes/renewal_automation.php
 * محرك التنبيهات والجدولة التلقائية للتجديدات وإشعارات الواتساب
 * نظام إنجاز للحلول الذكية
 */

require_once __DIR__ . '/../config/app.php';

/**
 * التأكد الذاتي من وجود جدول renewal_notifications وجميع أعمدته
 */
function ensureRenewalTableExists(): void {
    static $ensured = false;
    if ($ensured) return;
    try {
        $db = getDB();
        $db->exec("
            CREATE TABLE IF NOT EXISTS `renewal_notifications` (
              `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              `client_id` INT UNSIGNED NOT NULL,
              `cycle_end_date` DATE NOT NULL,
              `stage` INT NOT NULL COMMENT '60, 45, 30, 15, 7',
              `status` VARCHAR(20) NOT NULL DEFAULT 'pending_review' COMMENT 'pending_review, approved, sent, skipped, failed',
              `message` TEXT NOT NULL,
              `admin_notified_at` DATETIME NULL,
              `reviewed_at` DATETIME NULL,
              `reviewed_by` INT UNSIGNED NULL,
              `sent_at` DATETIME NULL,
              `response` TEXT NULL,
              `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
              `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              KEY `idx_client_cycle_stage` (`client_id`, `cycle_end_date`, `stage`),
              KEY `idx_status` (`status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");

        $desc = $db->query("SHOW COLUMNS FROM `renewal_notifications` LIKE 'updated_at'")->fetch();
        if (!$desc) {
            $db->exec("ALTER TABLE `renewal_notifications` ADD COLUMN `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP;");
        }
    } catch (Exception $e) {}
    $ensured = true;
}

// استدعاء التأكد الذاتي من الجدول فور تحميل الملف
ensureRenewalTableExists();

/**
 * إرسال رسالة واتساب مباشرة وتسجيلها في السجلات
 */
function sendWhatsappMessageDirect(string $mobile, string $message, ?int $clientId = null, string $msgType = 'renewal'): array {
    $db = getDB();
    $mobile = normalizeMobile($mobile);

    $apiUrl    = getSetting('whatsapp_api_url', '');
    $apiToken  = getSetting('whatsapp_api_token', '');
    $sessionId = getSetting('whatsapp_sender', '');

    $status   = 'failed';
    $response = '';

    if (!empty($apiUrl) && !empty($apiToken) && !empty($sessionId)) {
        $endpoint = rtrim($apiUrl, '/');
        if (strpos($endpoint, '/api/sessions') === false) {
            $endpoint = $endpoint . '/api/sessions/' . $sessionId . '/messages';
        }

        $payload = json_encode([
            'to'   => $mobile,
            'text' => $message,
        ]);

        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'x-api-key: ' . $apiToken
            ]
        ]);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $status = ($httpCode >= 200 && $httpCode < 300) ? 'sent' : 'failed';
    } else {
        $status   = 'sent'; // الوضع التجريبي عند عدم تكوين البوابة
        $response = 'API not configured — logged only';
    }

    // تسجيل في whatsapp_logs
    try {
        $stmt = $db->prepare("INSERT INTO whatsapp_logs (client_id, mobile, message, msg_type, status, response, sent_by, sent_at) VALUES (?, ?, ?, ?, ?, ?, ?, NOW())");
        $stmt->execute([$clientId ?: null, $mobile, $message, $msgType, $status, $response, currentUserId() ?: null]);
    } catch (Exception $e) {}

    return [
        'success'  => ($status === 'sent'),
        'status'   => $status,
        'response' => $response,
        'mobile'   => $mobile
    ];
}

/**
 * جلب قائمة العملاء الذين ينتهي اشتراكهم غداً (متبقي يوم واحد فقط)
 * لإشعار الإدمن بمتابعتهم أو إيقاف الخدمة في حال عدم السداد
 */
function getExpiringTomorrowClients(): array {
    $db = getDB();
    $stmt = $db->prepare("
        SELECT c.id as client_id, c.name as client_name, c.mobile, c.company_name, c.country, c.domain as client_domain,
               cs.id as sub_id, cs.plan_name, cs.price, cs.currency, cs.end_date,
               s.name as service_name,
               DATEDIFF(cs.end_date, CURDATE()) as days_left
        FROM client_subscriptions cs
        JOIN clients c ON c.id = cs.client_id
        JOIN services s ON s.id = cs.service_id
        WHERE cs.status = 'active'
          AND c.status = 1
          AND cs.end_date IS NOT NULL
          AND DATEDIFF(cs.end_date, CURDATE()) = 1
        ORDER BY c.name ASC
    ");
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $grouped = [];
    foreach ($rows as $r) {
        $cId = $r['client_id'];
        if (!isset($grouped[$cId])) {
            $grouped[$cId] = [
                'client_id'     => $cId,
                'client_name'   => $r['client_name'],
                'mobile'        => $r['mobile'],
                'company_name'  => $r['company_name'] ?? '',
                'country'       => $r['country'] ?? 'EG',
                'client_domain' => $r['client_domain'] ?? '',
                'end_date'      => $r['end_date'],
                'days_left'     => 1,
                'services'      => []
            ];
        }
        $grouped[$cId]['services'][] = $r['service_name'] . (!empty($r['plan_name']) ? " ({$r['plan_name']})" : "");
    }
    return array_values($grouped);
}

/**
 * جلب وتحديد العملاء المؤهلين لإرسال إشعارات التجديد (مراحل: 30، 15، ويومياً من 7 إلى 0)
 * عند 30 يوماً: يتطلب مراجعة واعتماد مرة واحدة من الإدمن.
 * إذا تم اعتماد أو إرسال مرحلة سابقة لنفس دورة الاشتراك، تُعتمد المراحل اللاحقة (15، 7..0) تلقائياً
 * مع استخدام نفس نص الرسالة المعتمدة وتحديث عدد الأيام المتبقية فقط.
 *
 * @param int $daysAhead عدد الأيام للأمام (1 تعني فحص المستحقين للإرسال غداً، 0 تعني فحص اليوم)
 */
function getRenewalCandidates(int $daysAhead = 1): array {
    $db = getDB();
    $companyName = getSetting('company_name', APP_NAME);

    // جلب جميع الاشتراكات النشطة التي تنتهي خلال 30 يوماً من التاريخ المستهدف
    $daysAheadInt = (int)$daysAhead;
    $stmt = $db->prepare("
        SELECT c.id as client_id, c.name as client_name, c.mobile, c.company_name, c.country, c.server_panel, c.domain as client_domain,
               cs.id as sub_id, cs.service_id, cs.plan_name, cs.currency, cs.original_price, cs.price, cs.end_date,
               s.name as service_name,
               DATEDIFF(cs.end_date, DATE_ADD(CURDATE(), INTERVAL {$daysAheadInt} DAY)) as days_left
        FROM client_subscriptions cs
        JOIN clients c ON c.id = cs.client_id
        JOIN services s ON s.id = cs.service_id
        WHERE cs.status = 'active'
          AND c.status = 1
          AND cs.end_date IS NOT NULL
          AND DATEDIFF(cs.end_date, DATE_ADD(CURDATE(), INTERVAL {$daysAheadInt} DAY)) BETWEEN 0 AND 30
          AND c.mobile IS NOT NULL AND c.mobile != ''
        ORDER BY cs.end_date ASC
    ");
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (empty($rows)) {
        return [];
    }

    // تجميع الاشتراكات لكل عميل
    $clients = [];
    foreach ($rows as $r) {
        $cId = $r['client_id'];
        if (!isset($clients[$cId])) {
            $clients[$cId] = [
                'id'            => $cId,
                'name'          => $r['client_name'],
                'mobile'        => $r['mobile'],
                'company_name'  => $r['company_name'] ?? '',
                'country'       => $r['country'] ?? 'EG',
                'server_panel'  => $r['server_panel'] ?? '',
                'client_domain' => $r['client_domain'] ?? '',
                'domain'        => $r['client_domain'] ?? '',
                'min_end_date'  => $r['end_date'],
                'min_days_left' => (int)$r['days_left'],
                'subscriptions' => []
            ];
        }
        if ((int)$r['days_left'] < $clients[$cId]['min_days_left']) {
            $clients[$cId]['min_days_left'] = (int)$r['days_left'];
            $clients[$cId]['min_end_date']  = $r['end_date'];
        }
        $clients[$cId]['subscriptions'][] = $r;
    }

    $candidates = [];

    foreach ($clients as $cId => $cData) {
        $daysLeft = $cData['min_days_left'];
        $cycleEndDate = $cData['min_end_date'];

        // تحديد المرحلة المناسبة بدقة: 30، 15، ثم يومياً من 7 إلى 0
        $stage = null;
        if ($daysLeft > 15 && $daysLeft <= 30) {
            $stage = 30;
        } elseif ($daysLeft > 7 && $daysLeft <= 15) {
            $stage = 15;
        } elseif ($daysLeft >= 0 && $daysLeft <= 7) {
            $stage = $daysLeft;
        }

        if ($stage === null) {
            continue; // العميل لم يدخل بعد في نطاق الـ 30 يوماً
        }

        // فحص هل للعميل إشعار نشط بالفعل (معتمد للجدولة أو بانتظار المراجعة) لنفس دورة الاشتراك الحالية
        $chkAnyActive = $db->prepare("
            SELECT id FROM renewal_notifications
            WHERE client_id = ?
              AND cycle_end_date = ?
              AND status IN ('pending_review', 'approved')
            LIMIT 1
        ");
        $chkAnyActive->execute([$cId, $cycleEndDate]);
        if ($chkAnyActive->fetchColumn()) {
            continue; // العميل مدرج بالفعل في خط التجديدات المعتمدة أو بانتظار الاعتماد
        }

        // فحص الاعتماد المسبق لنفس دورة الاشتراك (بما في ذلك من تم اعتمادهم سابقاً في مرحلة 60 يوم أو أي مرحلة سابقة)
        $chkPrev = $db->prepare("
            SELECT id, stage, status, message
            FROM renewal_notifications
            WHERE client_id = ?
              AND cycle_end_date = ?
              AND status IN ('approved', 'sent')
            ORDER BY id DESC
            LIMIT 1
        ");
        $chkPrev->execute([$cId, $cycleEndDate]);
        $prevApproved = $chkPrev->fetch(PDO::FETCH_ASSOC);
        $hasPriorApproval = !empty($prevApproved);

        // التحقق هل تم إنشاء إشعار لهذه المرحلة بالذات مسبقاً لنفس دورة التجديد
        $chkStage = $db->prepare("
            SELECT id, status, message, admin_notified_at
            FROM renewal_notifications
            WHERE client_id = ?
              AND cycle_end_date = ?
              AND stage = ?
            LIMIT 1
        ");
        $chkStage->execute([$cId, $cycleEndDate, $stage]);
        $existing = $chkStage->fetch(PDO::FETCH_ASSOC);

        if ($existing) {
            // إذا تم إرساله أو تخطيه أو فشل سابقاً، لا نعيد إدراجه ولا نكرر التنبيه اليومي
            if (in_array($existing['status'], ['sent', 'skipped', 'failed'])) {
                continue;
            }
            // إذا كان معتمداً أو قيد المراجعة، ندرجه كمرشح موجود مسبقاً
            $candidates[] = [
                'notification_id' => (int)$existing['id'],
                'client_id'       => $cId,
                'name'            => $cData['name'],
                'company_name'    => $cData['company_name'],
                'mobile'          => $cData['mobile'],
                'cycle_end_date'  => $cycleEndDate,
                'days_left'       => $daysLeft,
                'stage'           => $stage,
                'status'          => $existing['status'],
                'message'         => $existing['message'],
                'auto_approve'    => ($existing['status'] === 'approved'),
                'is_existing'     => true,
                'subscriptions'   => $cData['subscriptions']
            ];
            continue;
        }

        if ($hasPriorApproval) {
            // عميل معتمد مسبقاً في نفس الدورة: استخدام نفس النص المعتمد مع تحديث عبارة الأيام المتبقية
            $autoApprove = true;
            $finalMessage = updateRenewalMessageDaysPhrase($prevApproved['message'], $daysLeft);
            $candidateStatus = 'approved';
            $dueDate = formatDate($cycleEndDate);
            $totalFormatted = '';
        } else {
            // عميل جديد في هذه الدورة: صياغة رسالة جديدة وتحديد الحالة بانتظار المراجعة
            $autoApprove = false;
            $build = buildRenewalWhatsappMessage($cData, $cData['subscriptions'], $companyName, $daysLeft);
            $finalMessage = $build['message'];
            $candidateStatus = 'pending_review';
            $dueDate = $build['due_date'];
            $totalFormatted = $build['total_formatted'];
        }

        $candidates[] = [
            'notification_id' => 0,
            'client_id'       => $cId,
            'name'            => $cData['name'],
            'company_name'    => $cData['company_name'],
            'mobile'          => $cData['mobile'],
            'cycle_end_date'  => $cycleEndDate,
            'days_left'       => $daysLeft,
            'stage'           => $stage,
            'status'          => $candidateStatus,
            'message'         => $finalMessage,
            'due_date'        => $dueDate,
            'total_formatted' => $totalFormatted,
            'auto_approve'    => $autoApprove,
            'is_existing'     => false,
            'subscriptions'   => $cData['subscriptions']
        ];
    }

    return $candidates;
}

/**
 * مزامنة المرشحين الجدد في جدول renewal_notifications
 */
function syncCandidatesToDatabase(array &$candidates, bool $isAutoReview): array {
    $db = getDB();
    $newCount = 0;
    $pendingNew = 0;
    $autoApprovedNew = 0;

    foreach ($candidates as &$c) {
        if (!empty($c['is_existing']) && !empty($c['notification_id'])) {
            continue;
        }

        if (!empty($c['auto_approve'])) {
            $initStatus = 'approved';
            $stmt = $db->prepare("
                INSERT INTO renewal_notifications
                (client_id, cycle_end_date, stage, status, message, reviewed_at, created_at)
                VALUES (?, ?, ?, 'approved', ?, NOW(), NOW())
            ");
            $stmt->execute([
                $c['client_id'],
                $c['cycle_end_date'],
                $c['stage'],
                $c['message']
            ]);
            $autoApprovedNew++;
        } else {
            $initStatus = $isAutoReview ? 'pending_review' : 'approved';
            if ($initStatus === 'approved') {
                $stmt = $db->prepare("
                    INSERT INTO renewal_notifications
                    (client_id, cycle_end_date, stage, status, message, reviewed_at, created_at)
                    VALUES (?, ?, ?, 'approved', ?, NOW(), NOW())
                ");
                $autoApprovedNew++;
            } else {
                $stmt = $db->prepare("
                    INSERT INTO renewal_notifications
                    (client_id, cycle_end_date, stage, status, message, reviewed_at, created_at)
                    VALUES (?, ?, ?, 'pending_review', ?, NULL, NOW())
                ");
                $pendingNew++;
            }
            $stmt->execute([
                $c['client_id'],
                $c['cycle_end_date'],
                $c['stage'],
                $c['message']
            ]);
        }

        $c['notification_id'] = (int)$db->lastInsertId();
        $c['status'] = $initStatus;
        $newCount++;
    }

    return [
        'new_count'           => $newCount,
        'pending_count'       => $pendingNew,
        'auto_approved_count' => $autoApprovedNew,
    ];
}

/**
 * مزامنة المرشحين الجدد وإدراجهم في قائمة بانتظار المراجعة فوراً
 * تُستدعى تلقائياً عند فتح مركز التجديدات لضمان التحديث اللحظي دائماً
 */
function syncRenewalCandidates(): int {
    $candidates = getRenewalCandidates(1);
    $isAutoReview = (getSetting('renewal_auto_review', '1') === '1');
    $res = syncCandidatesToDatabase($candidates, $isAutoReview);
    return $res['new_count'] ?? 0;
}

/**
 * إرسال ملخص واتساب لرقم الإدمن (01028855779)
 * يحتوي على العملاء المقرر إرسال رسائل لهم غداً، بالإضافة للعملاء الذين ينتهي اشتراكهم غداً
 */
function sendAdminDigestNotification(array $candidates, array $expiringTomorrow, bool $isAutoReview): array {
    $adminMobile = getSetting('renewal_admin_mobile', '201028855779');
    $db = getDB();

    if (empty($adminMobile)) {
        return ['success' => false, 'message' => 'رقم واتساب الإدمن غير محدد في الإعدادات.'];
    }

    $lines = [];
    $reviewCandidates = array_values(array_filter($candidates, fn($c) => empty($c['auto_approve'])));
    $autoApprovedCandidates = array_values(array_filter($candidates, fn($c) => !empty($c['auto_approve'])));

    if ($isAutoReview) {
        // وضع المراجعة مفعل: يصل ملخص بالمرشحين الجدد للمراجعة
        $lines[] = "🔔 *إنجاز للحلول الذكية - تذكير التجديدات اليومي*";
        $lines[] = "عزيزي المدير، إليك ملخص الاشتراكات والتجديدات المستحقة:";
        $lines[] = "";

        if (!empty($reviewCandidates)) {
            $lines[] = "📋 *إشعارات مجدولة للمراجعة والاعتماد:* (" . count($reviewCandidates) . " عميل)";
            $i = 1;
            foreach ($reviewCandidates as $c) {
                $comp = !empty($c['company_name']) ? " ({$c['company_name']})" : "";
                $stageText = formatRenewalStageLabel((int)$c['stage']);
                $lines[] = "{$i}. *{$c['name']}*{$comp}";
                $lines[] = "   • {$stageText} | ينتهي: {$c['cycle_end_date']}";
                $i++;
            }
            $lines[] = "";
        } else {
            $lines[] = "✅ لا توجد إشعارات تجديد جديدة تتطلب المراجعة غداً.";
            $lines[] = "";
        }

        if (!empty($autoApprovedCandidates)) {
            $lines[] = "🤖 وتم جدولة (" . count($autoApprovedCandidates) . ") إشعار متابعة تلقائية لمراحل لاحقة لعملاء معتمدين مسبقاً.";
            $lines[] = "";
        }

        if (!empty($expiringTomorrow)) {
            $lines[] = "⚠️ *تنبيه عاجل: عملاء ينتهي اشتراكهم غداً (متبقي يوم واحد):* (" . count($expiringTomorrow) . " عميل)";
            $j = 1;
            foreach ($expiringTomorrow as $exp) {
                $dom = !empty($exp['client_domain']) ? " - " . $exp['client_domain'] : "";
                $lines[] = "{$j}. *{$exp['client_name']}*{$dom} (هاتف: {$exp['mobile']})";
                $j++;
            }
            $lines[] = "   _(يرجى المتابعة العاجلة أو إيقاف الخدمة في حال عدم السداد)_";
            $lines[] = "";
        }

        $lines[] = "🔗 *رابط مراجعة واعتماد الرسائل:*";
        $lines[] = "https://admin.enjaz.cloud/reports/renewals_hub.php";
    } else {
        // وضع الإرسال المباشر مفعل: الإدمن يتلقى فقط تنبيهات الـ 7 أيام فأقل ومن ينتهي اشتراكه غداً
        $stage7List = array_filter($candidates, fn($c) => (int)$c['stage'] <= 7);

        // إذا لم يكن هناك عملاء 7 أيام ولا من ينتهي غداً، لا داعي لإزعاج الإدمن
        if (empty($stage7List) && empty($expiringTomorrow)) {
            return ['success' => true, 'message' => 'لا توجد تنبيهات عاجلة للإدمن اليوم.'];
        }

        $lines[] = "🔔 *إنجاز للحلول الذكية - تنبيهات التجديد العاجلة*";
        $lines[] = "";

        if (!empty($expiringTomorrow)) {
            $lines[] = "⚠️ *عملاء ينتهي اشتراكهم غداً (متبقي يوم واحد):* (" . count($expiringTomorrow) . " عميل)";
            $j = 1;
            foreach ($expiringTomorrow as $exp) {
                $dom = !empty($exp['client_domain']) ? " - " . $exp['client_domain'] : "";
                $lines[] = "{$j}. *{$exp['client_name']}*{$dom} (هاتف: {$exp['mobile']})";
                $j++;
            }
            $lines[] = "   _(يرجى المتابعة أو إيقاف الخدمة في حال عدم السداد)_";
            $lines[] = "";
        }

        if (!empty($stage7List)) {
            $lines[] = "⏳ *عملاء في مرحلة الـ 7 أيام الأخيرة (تم إرسال إشعار التجديد لهم):* (" . count($stage7List) . " عميل)";
            $i = 1;
            foreach ($stage7List as $c) {
                $lines[] = "{$i}. *{$c['name']}* (تاريخ الانتهاء: {$c['cycle_end_date']})";
                $i++;
            }
            $lines[] = "";
        }

        $lines[] = "🔗 متابعة تقرير التجديدات: https://admin.enjaz.cloud/reports/renewals.php";
    }

    $digestMessage = implode("\n", $lines);
    $res = sendWhatsappMessageDirect($adminMobile, $digestMessage, null, 'renewal_admin_alert');

    // تحديث تاريخ تنبيه الإدمن للمرشحين
    if ($res['success'] && !empty($candidates)) {
        $notifIds = array_filter(array_column($candidates, 'notification_id'));
        if (!empty($notifIds)) {
            $placeholders = implode(',', array_fill(0, count($notifIds), '?'));
            $db->prepare("UPDATE renewal_notifications SET admin_notified_at = NOW() WHERE id IN ($placeholders)")->execute($notifIds);
        }
    }

    return $res;
}

/**
 * إرسال الرسائل المعتمدة في جدول renewal_notifications
 */
function dispatchApprovedRenewalMessages(): array {
    $db = getDB();

    $stmt = $db->query("
        SELECT rn.*, c.name as client_name, c.mobile
        FROM renewal_notifications rn
        JOIN clients c ON c.id = rn.client_id
        WHERE rn.status = 'approved'
          AND c.status = 1
          AND CURDATE() >= DATE_SUB(rn.cycle_end_date, INTERVAL rn.stage DAY)
          AND EXISTS (
              SELECT 1 FROM client_subscriptions cs
              WHERE cs.client_id = rn.client_id
                AND cs.status = 'active'
                AND cs.end_date = rn.cycle_end_date
          )
        ORDER BY rn.id ASC
    ");
    $approvedList = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (empty($approvedList)) {
        return ['count' => 0, 'sent' => 0, 'failed' => 0];
    }

    $sentCount   = 0;
    $failedCount = 0;

    foreach ($approvedList as $item) {
        $res = sendWhatsappMessageDirect($item['mobile'], $item['message'], (int)$item['client_id'], 'renewal');

        if ($res['success']) {
            $db->prepare("UPDATE renewal_notifications SET status = 'sent', sent_at = NOW(), response = ? WHERE id = ?")
               ->execute([$res['response'], $item['id']]);
            $sentCount++;
        } else {
            $db->prepare("UPDATE renewal_notifications SET status = 'failed', response = ? WHERE id = ?")
               ->execute([$res['response'], $item['id']]);
            $failedCount++;
        }

        // تأخير عشوائي آمن بين الرسائل لمنع الحظر وتقليل الحمل
        sleep(rand(3, 7));
    }

    return [
        'count'  => count($approvedList),
        'sent'   => $sentCount,
        'failed' => $failedCount
    ];
}

/**
 * إرسال رسائل التجديد المعتمدة للعملاء في موعد الإرسال الصباحي (الافتراضي 11:00 صباحاً)
 * يفحص التوقيت وحالة الرسائل وتواريخ استحقاق المراحل
 */
function runDailyRenewalDispatch(bool $isManual = false): array {
    $db = getDB();
    $sendHour     = getSetting('renewal_send_hour', '11:00');
    $lastDispatch = getSetting('renewal_last_dispatch_date', '');
    $todayDate    = date('Y-m-d');
    $currentTime  = date('H:i');

    if (!$isManual) {
        // تأكد أنه لم ينفذ الإرسال الصباحي اليوم بالفعل
        if (!empty($lastDispatch) && substr($lastDispatch, 0, 10) === $todayDate) {
            return [
                'skipped' => true,
                'reason'  => 'تم تنفيذ الإرسال الصباحي للتجديدات المعتمدة اليوم بالفعل بتاريخ: ' . $lastDispatch
            ];
        }

        // إذا لم يحن موعد الإرسال الصباحي المحدد بعد
        if ($currentTime < $sendHour) {
            return [
                'skipped' => true,
                'reason'  => "لم يحن موعد الإرسال الصباحي بعد (الموعد المحدد: {$sendHour}، الوقت الحالي: {$currentTime})"
            ];
        }
    }

    // إرسال الرسائل المعتمدة التي حان موعد استحقاقها اليوم أو سابقاً
    $dispatchResult = dispatchApprovedRenewalMessages();

    // تحديث تاريخ آخر إرسال صباحي
    try {
        $chk = $db->prepare("SELECT COUNT(*) FROM settings WHERE `key` = 'renewal_last_dispatch_date'");
        $chk->execute();
        if ((int)$chk->fetchColumn() === 0) {
            $db->prepare("INSERT INTO settings (`key`, `value`) VALUES ('renewal_last_dispatch_date', ?)")->execute([date('Y-m-d H:i:s')]);
        } else {
            $db->prepare("UPDATE settings SET value = ? WHERE `key` = 'renewal_last_dispatch_date'")->execute([date('Y-m-d H:i:s')]);
        }
    } catch (Exception $e) {}

    return [
        'skipped'         => false,
        'dispatch_result' => $dispatchResult
    ];
}

/**
 * تشغيل دورة الفحص الكاملة (تنفذ عبر الـ Cron Job أو يدوياً عبر زر الفحص)
 *
 * @param bool $isManual إذا كان تشغيلاً يدوياً يتم تنفيذه فوراً متجاوزاً فحص التوقيت اليومي
 */
function runRenewalDailyRoutine(bool $isManual = false): array {
    $db = getDB();
    $isAutoReview = (getSetting('renewal_auto_review', '1') === '1');
    $alertHour    = getSetting('renewal_alert_hour', '20:00');
    $lastCheck    = getSetting('renewal_last_check_date', '');
    $todayDate    = date('Y-m-d');
    $currentTime  = date('H:i');

    // إذا كان التشغيل تلقائياً (عبر الكرون)، نتأكد أنه لم ينفذ اليوم بالفعل، وأنه قد حان الوقت المحدد
    if (!$isManual) {
        if (!empty($lastCheck) && substr($lastCheck, 0, 10) === $todayDate) {
            return [
                'skipped' => true,
                'reason'  => 'تم فحص وإرسال تنبيهات التجديد اليوم بالفعل بتاريخ: ' . $lastCheck
            ];
        }

        // إذا لم يحن موعد الإرسال اليومي المحدد بعد
        if ($currentTime < $alertHour) {
            return [
                'skipped' => true,
                'reason'  => "لم يحن موعد التنبيه اليومي بعد (الموعد المحدد: {$alertHour}، الوقت الحالي: {$currentTime})"
            ];
        }
    }

    // 1. جلب عملاء الغد للتذكيرات (مراحل: 30, 15, ويومياً 7..0)
    $candidates = getRenewalCandidates(1);

    // 2. جلب العملاء الذين ينتهي اشتراكهم غداً (متبقي يوم واحد)
    $expiringTomorrow = getExpiringTomorrowClients();

    // 3. مزامنة المرشحين في جدول renewal_notifications
    syncCandidatesToDatabase($candidates, $isAutoReview);

    // 4. إرسال تنبيه للإدمن على الواتساب فقط إذا كان هناك عملاء جدد يتطلبون مراجعة أو ينتهي اشتراكهم غداً
    $reviewCandidates = array_filter($candidates, fn($c) => empty($c['auto_approve']));
    $adminResult = ['success' => false, 'message' => 'لا توجد تنبيهات تتطلب مراجعة الإدمن اليوم'];
    if (!empty($reviewCandidates) || !empty($expiringTomorrow) || $isManual) {
        $adminResult = sendAdminDigestNotification($candidates, $expiringTomorrow, $isAutoReview);
    }

    // 5. إذا كان وضع الإرسال التلقائي المباشر مفعلاً (المراجعة = 0)، نقوم بإرسال الرسائل المعتمدة
    $dispatchResult = ['count' => 0, 'sent' => 0, 'failed' => 0];
    if (!$isAutoReview) {
        $dispatchResult = dispatchApprovedRenewalMessages();
    }

    // تحديث تاريخ آخر فحص
    try {
        $chk = $db->prepare("SELECT COUNT(*) FROM settings WHERE `key` = 'renewal_last_check_date'");
        $chk->execute();
        if ((int)$chk->fetchColumn() === 0) {
            $db->prepare("INSERT INTO settings (`key`, `value`) VALUES ('renewal_last_check_date', ?)")->execute([date('Y-m-d H:i:s')]);
        } else {
            $db->prepare("UPDATE settings SET value = ? WHERE `key` = 'renewal_last_check_date'")->execute([date('Y-m-d H:i:s')]);
        }
    } catch (Exception $e) {}

    return [
        'skipped'            => false,
        'is_review_mode'     => $isAutoReview,
        'candidates_count'   => count($candidates),
        'expiring_tomorrow'  => count($expiringTomorrow),
        'admin_notification' => $adminResult,
        'dispatch_result'    => $dispatchResult
    ];
}
