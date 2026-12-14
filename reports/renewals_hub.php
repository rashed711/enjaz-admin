<?php
/**
 * reports/renewals_hub.php - مركز التجديدات الموحد (نسخة تجريبية متكاملة)
 * يجمع بين: مراجعة واعتماد رسائل الواتساب الذكية + جدول وفلاتر التجديدات المتقدمة
 * نظام إنجاز للحلول الذكية
 */
require_once dirname(__DIR__) . '/config/app.php';
requireLogin();
if (!hasPermission('view_reports') && !hasPermission('send_whatsapp')) {
    requirePermission('view_reports');
}
require_once INCLUDES_PATH . '/renewal_automation.php';

// التأكد التام من وجود جدول الإشعارات
ensureRenewalTableExists();

$db = getDB();
$activeTab = clean($_GET['tab'] ?? 'pending');
if (!in_array($activeTab, ['pending', 'approved', 'table', 'history'])) {
    $activeTab = 'pending';
}

$isAutoReview = (getSetting('renewal_auto_review', '1') === '1');
$adminMobile  = getSetting('renewal_admin_mobile', '201028855779');

// ─────────────────────────────────────────────────────────────────
// معالجة طلبات الـ POST (الاعتماد، الإرسال الفوري، الجدولة، الفحص)
// ─────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf()) {
        setFlash('error', 'خطأ في التحقق من الأمان.');
        header("Location: renewals_hub.php?tab={$activeTab}");
        exit;
    }

    $action = clean($_POST['action'] ?? '');
    $returnTab = clean($_POST['return_tab'] ?? $_GET['tab'] ?? 'pending');
    if (!in_array($returnTab, ['pending', 'approved', 'table', 'history'], true)) {
        $returnTab = 'pending';
    }
    $returnQuery = "tab={$returnTab}";
    if ($returnTab === 'pending') {
        $retStage = clean($_POST['return_stage'] ?? $_GET['stage'] ?? '');
        $retStatus = clean($_POST['return_status_filter'] ?? $_GET['status_filter'] ?? '');
        if ($retStage !== '') $returnQuery .= "&stage=" . urlencode($retStage);
        if ($retStatus !== '') $returnQuery .= "&status_filter=" . urlencode($retStatus);
    }

    // 1. تشغيل الفحص اليدوي فوراً
    if ($action === 'run_check') {
        $routine = runRenewalDailyRoutine(true);
        $found = $routine['candidates_count'] ?? 0;
        $expiring = $routine['expiring_tomorrow'] ?? 0;
        $adminStatus = ($routine['admin_notification']['status'] ?? '') === 'sent' ? 'وتم إرسال ملخص لواتساب الإدمن بنجاح.' : '';
        setFlash('success', "تم فحص التجديدات بنجاح! تم رصد ({$found}) إشعار تجديد، و ({$expiring}) عميل ينتهي اشتراكه غداً. {$adminStatus}");
        header("Location: renewals_hub.php?tab={$returnTab}");
        exit;
    }

    // 2. إرسال فوري لإشعار عميل مفرد
    if ($action === 'send_single') {
        $notifId = (int)($_POST['notification_id'] ?? 0);
        $customMessage = trim($_POST['message'] ?? '');

        $stmt = $db->prepare("
            SELECT rn.*, c.mobile, c.name as client_name
            FROM renewal_notifications rn
            JOIN clients c ON c.id = rn.client_id
            WHERE rn.id = ?
        ");
        $stmt->execute([$notifId]);
        $item = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($item) {
            $msgToSend = !empty($customMessage) ? $customMessage : $item['message'];
            $res = sendWhatsappMessageDirect($item['mobile'], $msgToSend, (int)$item['client_id'], 'renewal');

            if ($res['success']) {
                $db->prepare("
                    UPDATE renewal_notifications 
                    SET message = ?, status = 'sent', reviewed_at = NOW(), reviewed_by = ?, sent_at = NOW(), response = ?
                    WHERE id = ?
                ")->execute([$msgToSend, currentUserId(), $res['response'], $notifId]);
                setFlash('success', "تم إرسال إشعار التجديد بنجاح للعميل: {$item['client_name']}");
            } else {
                $db->prepare("
                    UPDATE renewal_notifications 
                    SET message = ?, status = 'failed', reviewed_at = NOW(), reviewed_by = ?, response = ?
                    WHERE id = ?
                ")->execute([$msgToSend, currentUserId(), $res['response'], $notifId]);
                setFlash('error', "فشل إرسال الإشعار للعميل ({$item['client_name']}): " . e($res['response']));
            }
        }
        header("Location: renewals_hub.php?{$returnQuery}");
        exit;
    }

    // 3. اعتماد للجدولة الصباحية فقط
    if ($action === 'approve_single') {
        $notifId = (int)($_POST['notification_id'] ?? 0);
        $customMessage = trim($_POST['message'] ?? '');
        $stmt = $db->prepare("UPDATE renewal_notifications SET message = COALESCE(NULLIF(?, ''), message), status = 'approved', reviewed_at = NOW(), reviewed_by = ? WHERE id = ?");
        $stmt->execute([$customMessage, currentUserId(), $notifId]);
        setFlash('success', 'تم اعتماد الرسالة، وسيتم إرسالها تلقائياً في موعد الإرسال الصباحي.');
        header("Location: renewals_hub.php?{$returnQuery}");
        exit;
    }

    // 4. تخطي العميل
    if ($action === 'skip_single') {
        $notifId = (int)($_POST['notification_id'] ?? 0);
        $stmt = $db->prepare("UPDATE renewal_notifications SET status = 'skipped', reviewed_at = NOW(), reviewed_by = ? WHERE id = ?");
        $stmt->execute([currentUserId(), $notifId]);
        setFlash('info', 'تم تخطي هذا الإشعار.');
        header("Location: renewals_hub.php?{$returnQuery}");
        exit;
    }

    // إعادة الإشعار من المعتمد أو الفاشل إلى بانتظار المراجعة مع تحديث عدد الأيام المتبقية لتاريخ اليوم الفعلي
    if ($action === 'revert_to_pending') {
        $notifId = (int)($_POST['notification_id'] ?? 0);
        $stmtInfo = $db->prepare("
            SELECT rn.id, rn.message, rn.cycle_end_date, c.name as client_name,
                   DATEDIFF(rn.cycle_end_date, CURDATE()) as actual_days_left
            FROM renewal_notifications rn
            JOIN clients c ON c.id = rn.client_id
            WHERE rn.id = ?
        ");
        $stmtInfo->execute([$notifId]);
        $notifRow = $stmtInfo->fetch(PDO::FETCH_ASSOC);

        if ($notifRow) {
            $actualDaysLeft = (int)$notifRow['actual_days_left'];
            $updatedMessage = updateRenewalMessageDaysPhrase($notifRow['message'], $actualDaysLeft);
            $stmtUpd = $db->prepare("
                UPDATE renewal_notifications
                SET message = ?, status = 'pending_review', reviewed_at = NULL, reviewed_by = NULL, sent_at = NULL, response = NULL
                WHERE id = ?
            ");
            $stmtUpd->execute([$updatedMessage, $notifId]);
            setFlash('success', "تمت إعادة إشعار ({$notifRow['client_name']}) إلى بانتظار المراجعة، وتم تحديث نص الرسالة بعدد الأيام المتبقية الفعلي اليوم (" . trim(formatRenewalDaysPhrase($actualDaysLeft)) . ").");
        } else {
            setFlash('error', 'لم يتم العثور على الإشعار المطلوب.');
        }
        header('Location: renewals_hub.php?tab=pending&stage=all&status_filter=pending');
        exit;
    }

    // 5. اعتماد وجدولة الرسائل المحددة جماعياً للإرسال الصباحي
    if ($action === 'bulk_approve') {
        $selectedIds = $_POST['selected_ids'] ?? [];
        if (empty($selectedIds)) {
            setFlash('error', 'يرجى تحديد إشعار واحد على الأقل.');
            header("Location: renewals_hub.php?tab={$returnTab}");
            exit;
        }

        $approvedCount = 0;
        foreach ($selectedIds as $id) {
            $id = (int)$id;
            $customMsg = trim($_POST["message_{$id}"] ?? '');
            $stmt = $db->prepare("
                UPDATE renewal_notifications 
                SET message = COALESCE(NULLIF(?, ''), message), status = 'approved', reviewed_at = NOW(), reviewed_by = ?
                WHERE id = ? AND status = 'pending_review'
            ");
            $stmt->execute([$customMsg, currentUserId(), $id]);
            $approvedCount++;
        }

        setFlash('success', "تم اعتماد وجدولة ({$approvedCount}) إشعار بنجاح! سيتم إرسالها تلقائياً للعملاء في موعد الإرسال الصباحي المجدول.");
        header('Location: renewals_hub.php?tab=approved');
        exit;
    }

    // 6. اعتماد وإرسال الرسائل المحددة جماعياً الآن مباشرة عبر الواتساب
    if ($action === 'bulk_send') {
        $selectedIds = $_POST['selected_ids'] ?? [];
        if (empty($selectedIds)) {
            setFlash('error', 'يرجى تحديد إشعار واحد على الأقل.');
            header('Location: renewals_hub.php?tab=pending');
            exit;
        }

        $sentCount = 0;
        $failedCount = 0;

        foreach ($selectedIds as $id) {
            $id = (int)$id;
            $stmt = $db->prepare("
                SELECT rn.*, c.mobile, c.name as client_name
                FROM renewal_notifications rn
                JOIN clients c ON c.id = rn.client_id
                WHERE rn.id = ?
            ");
            $stmt->execute([$id]);
            $item = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($item) {
                $customMsg = trim($_POST["message_{$id}"] ?? '');
                $msgToSend = !empty($customMsg) ? $customMsg : $item['message'];

                $res = sendWhatsappMessageDirect($item['mobile'], $msgToSend, (int)$item['client_id'], 'renewal');

                if ($res['success']) {
                    $db->prepare("
                        UPDATE renewal_notifications 
                        SET message = ?, status = 'sent', reviewed_at = NOW(), reviewed_by = ?, sent_at = NOW(), response = ?
                        WHERE id = ?
                    ")->execute([$msgToSend, currentUserId(), $res['response'], $id]);
                    $sentCount++;
                } else {
                    $db->prepare("
                        UPDATE renewal_notifications 
                        SET message = ?, status = 'failed', reviewed_at = NOW(), reviewed_by = ?, response = ?
                        WHERE id = ?
                    ")->execute([$msgToSend, currentUserId(), $res['response'], $id]);
                    $failedCount++;
                }
                usleep(500000); // نصف ثانية فاصل أمان
            }
        }

        if ($failedCount === 0) {
            setFlash('success', "تم إرسال ({$sentCount}) إشعار تجديد بنجاح للعملاء الآن!");
        } else {
            setFlash('warning', "تم إرسال ({$sentCount}) إشعار بنجاح، بينما تعذر إرسال ({$failedCount}) إشعار.");
        }

        header('Location: renewals_hub.php?tab=history');
        exit;
    }

    // 7. إرسال جميع الرسائل المعتمدة فوراً من تبويب المعتمد
    if ($action === 'send_all_approved') {
        $sendAllForced = isset($_POST['send_all_forced']) && $_POST['send_all_forced'] === '1';
        $sql = "
            SELECT rn.*, c.mobile, c.name as client_name
            FROM renewal_notifications rn
            JOIN clients c ON c.id = rn.client_id
            WHERE rn.status = 'approved'
              AND c.status = 1
              AND EXISTS (
                  SELECT 1 FROM client_subscriptions cs
                  WHERE cs.client_id = rn.client_id
                    AND cs.status = 'active'
                    AND cs.end_date = rn.cycle_end_date
              )
        ";
        if (!$sendAllForced) {
            $sql .= " AND CURDATE() >= DATE_SUB(rn.cycle_end_date, INTERVAL rn.stage DAY)";
        }
        $sql .= " ORDER BY rn.id ASC";

        $stmt = $db->query($sql);
        $approvedItems = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($approvedItems)) {
            setFlash('info', 'لا توجد رسائل معتمدة مستحقة للإرسال اليوم. باقي العملاء مجدولون لمواعيد مراحلهم القادمة تلقائياً دون إزعاجهم.');
            header('Location: renewals_hub.php?tab=approved');
            exit;
        }

        $sentCount = 0;
        $failedCount = 0;

        foreach ($approvedItems as $item) {
            $res = sendWhatsappMessageDirect($item['mobile'], $item['message'], (int)$item['client_id'], 'renewal');
            if ($res['success']) {
                $db->prepare("
                    UPDATE renewal_notifications 
                    SET status = 'sent', sent_at = NOW(), response = ?
                    WHERE id = ?
                ")->execute([$res['response'], $item['id']]);
                $sentCount++;
            } else {
                $db->prepare("
                    UPDATE renewal_notifications 
                    SET status = 'failed', response = ?
                    WHERE id = ?
                ")->execute([$res['response'], $item['id']]);
                $failedCount++;
            }
            usleep(500000);
        }

        setFlash('success', "تم إرسال ({$sentCount}) رسالة معتمدة فوراً للعملاء بنجاح!");
        header("Location: renewals_hub.php?tab={$returnTab}");
        exit;
    }
}

// ─────────────────────────────────────────────────────────────────
// مزامنة المرشحين الجدد لحظياً عند فتح المركز لضمان التحديث التلقائي
// ─────────────────────────────────────────────────────────────────
try {
    require_once INCLUDES_PATH . '/renewal_automation.php';
    syncRenewalCandidates();
} catch (\Throwable $e) {}

// ─────────────────────────────────────────────────────────────────
// جلب الإحصائيات العامة للمركز
// ─────────────────────────────────────────────────────────────────
$pendingCount = 0;
$approvedCount = 0;
$sentTodayCount = 0;
$urgent7DaysCount = 0;
$failedCount = 0;

try {
    $pendingCount = (int)$db->query("SELECT COUNT(*) FROM renewal_notifications rn JOIN clients c ON c.id = rn.client_id WHERE rn.status = 'pending_review' AND c.status = 1")->fetchColumn();
    $approvedCount = (int)$db->query("SELECT COUNT(*) FROM renewal_notifications rn JOIN clients c ON c.id = rn.client_id WHERE rn.status = 'approved' AND c.status = 1")->fetchColumn();
    $sentTodayCount = (int)$db->query("SELECT COUNT(*) FROM renewal_notifications rn JOIN clients c ON c.id = rn.client_id WHERE rn.status = 'sent' AND c.status = 1 AND DATE(rn.sent_at) = CURDATE()")->fetchColumn();
    $urgent7DaysCount = (int)$db->query("SELECT COUNT(DISTINCT cs.client_id) FROM client_subscriptions cs JOIN clients c ON c.id = cs.client_id WHERE cs.status = 'active' AND c.status = 1 AND cs.end_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 7 DAY)")->fetchColumn();
    $failedCount = (int)$db->query("SELECT COUNT(*) FROM renewal_notifications rn JOIN clients c ON c.id = rn.client_id WHERE rn.status = 'failed' AND c.status = 1")->fetchColumn();
} catch (\Throwable $e) {}

// ─────────────────────────────────────────────────────────────────
// تجهيز بيانات التبويب النشط
// ─────────────────────────────────────────────────────────────────

// 1. بيانات تبويب: بانتظار المراجعة ودليل المراحل الدائم (pending)
$pendingItems = [];
$directoryClients = [];
$stageCounts = [30 => 0, 15 => 0, 7 => 0];
$totalDirectoryCount = 0;
$sentCountInDirectory = 0;

if ($activeTab === 'pending') {
    // المرحلة الافتراضية هي 30 يوم إلا إذا حدد المستخدم مرحلة أخرى أو 'all'
    $rawStage = $_GET['stage'] ?? '30';
    $stageFilter = ($rawStage === 'all') ? null : (int)$rawStage;

    // الحالة الافتراضية هي 'pending' (بانتظار المراجعة والاعتماد فقط) حتى لا يختلط المعتمد/المرسل مع المطلوب اعتماده
    $statusFilter = clean($_GET['status_filter'] ?? 'pending');

    try {
        // جلب الرسائل المعلقة للمراجعة الحالية (للعملاء النشطين فقط)
        $wherePending = "rn.status = 'pending_review' AND c.status = 1";
        $paramsPending = [];
        if ($stageFilter !== null) {
            if ($stageFilter === 7) {
                $wherePending .= " AND rn.stage BETWEEN 0 AND 7";
            } else {
                $wherePending .= " AND rn.stage = ?";
                $paramsPending[] = $stageFilter;
            }
        }

        $stmtPending = $db->prepare("
            SELECT rn.*, 
                   c.name as client_name, c.company_name, c.mobile, c.country, c.domain as client_domain,
                   DATEDIFF(rn.cycle_end_date, CURDATE()) as days_left
            FROM renewal_notifications rn
            JOIN clients c ON c.id = rn.client_id
            WHERE {$wherePending}
            ORDER BY rn.stage ASC, rn.cycle_end_date ASC
        ");
        $stmtPending->execute($paramsPending);
        $pendingItems = $stmtPending->fetchAll(PDO::FETCH_ASSOC);

        // جلب دليل مراحل جميع العملاء النشطين (خريطة المتابعة الدائمة لجميع المشتركين خلال 30 يوماً)
        $stmtAll = $db->query("
            SELECT cs.id as sub_id, cs.client_id, cs.price, cs.currency, cs.end_date, cs.plan_name,
                   c.name as client_name, c.mobile, c.company_name, c.country, c.domain as client_domain,
                   s.name as service_name,
                   DATEDIFF(cs.end_date, CURDATE()) as days_left
            FROM client_subscriptions cs
            JOIN clients c ON c.id = cs.client_id
            JOIN services s ON s.id = cs.service_id
            WHERE cs.status = 'active'
              AND c.status = 1
              AND cs.end_date IS NOT NULL
              AND DATEDIFF(cs.end_date, CURDATE()) BETWEEN 0 AND 30
            ORDER BY cs.end_date ASC
        ");
        $allSubRows = $stmtAll->fetchAll(PDO::FETCH_ASSOC);

        $groupedDir = [];
        foreach ($allSubRows as $r) {
            $cId = (int)$r['client_id'];
            if (!isset($groupedDir[$cId])) {
                $groupedDir[$cId] = [
                    'client_id'     => $cId,
                    'client_name'   => $r['client_name'],
                    'mobile'        => $r['mobile'],
                    'company_name'  => $r['company_name'],
                    'country'       => $r['country'] ?? 'EG',
                    'client_domain' => $r['client_domain'],
                    'min_end_date'  => $r['end_date'],
                    'min_days_left' => (int)$r['days_left'],
                    'services'      => [],
                    'stage'         => null,
                    'notif'         => null,
                ];
            }
            if ((int)$r['days_left'] < $groupedDir[$cId]['min_days_left']) {
                $groupedDir[$cId]['min_days_left'] = (int)$r['days_left'];
                $groupedDir[$cId]['min_end_date']  = $r['end_date'];
            }
            $groupedDir[$cId]['services'][] = $r['service_name'] . (!empty($r['plan_name']) ? " ({$r['plan_name']})" : "");
        }

        if (!empty($groupedDir)) {
            $clientIds = array_keys($groupedDir);
            $inPlaceholders = implode(',', array_fill(0, count($clientIds), '?'));
            $stmtNotifs = $db->prepare("
                SELECT rn.* 
                FROM renewal_notifications rn
                WHERE rn.client_id IN ($inPlaceholders)
                ORDER BY rn.id DESC
            ");
            $stmtNotifs->execute($clientIds);
            $allNotifs = $stmtNotifs->fetchAll(PDO::FETCH_ASSOC);

            $notifMap = [];
            foreach ($allNotifs as $n) {
                $k = $n['client_id'] . '_' . $n['cycle_end_date'];
                if (!isset($notifMap[$k])) {
                    $notifMap[$k] = $n;
                }
            }

            foreach ($groupedDir as $cId => &$item) {
                $days = $item['min_days_left'];
                $st = null;
                if ($days > 15 && $days <= 30) $st = 30;
                elseif ($days > 7 && $days <= 15) $st = 15;
                elseif ($days >= 0 && $days <= 7) $st = $days;

                $item['stage'] = $st;
                if ($st === 30) {
                    $stageCounts[30]++;
                } elseif ($st === 15) {
                    $stageCounts[15]++;
                } elseif ($st !== null && $st >= 0 && $st <= 7) {
                    $stageCounts[7]++;
                }

                $k = $cId . '_' . $item['min_end_date'];
                $item['notif'] = $notifMap[$k] ?? null;

                if (!empty($item['notif']) && $item['notif']['status'] === 'sent') {
                    $sentCountInDirectory++;
                }
            }
            unset($item);
        }

        // دمج كافة الإشعارات المعلقة بانتظار المراجعة (حتى لو كانت مستعادة من مرحلة 60 يوم أو منتهية) حتى لا تضيع أبداً
        $stmtAllPendingRows = $db->query("
            SELECT rn.*, 
                   c.name as client_name, c.company_name, c.mobile, c.country, c.domain as client_domain,
                   DATEDIFF(rn.cycle_end_date, CURDATE()) as days_left
            FROM renewal_notifications rn
            JOIN clients c ON c.id = rn.client_id
            WHERE rn.status = 'pending_review' AND c.status = 1
            ORDER BY rn.cycle_end_date ASC, rn.id DESC
        ");
        $allPendingRows = $stmtAllPendingRows->fetchAll(PDO::FETCH_ASSOC);

        foreach ($allPendingRows as $pRow) {
            $pClientId = (int)$pRow['client_id'];
            if (isset($groupedDir[$pClientId])) {
                $groupedDir[$pClientId]['notif'] = $pRow;
            } else {
                // جلب خدمات العميل للعرض
                $svcStmt = $db->prepare("
                    SELECT s.name as service_name, cs.plan_name
                    FROM client_subscriptions cs
                    JOIN services s ON s.id = cs.service_id
                    WHERE cs.client_id = ? AND cs.status = 'active'
                ");
                $svcStmt->execute([$pClientId]);
                $svcRows = $svcStmt->fetchAll(PDO::FETCH_ASSOC);
                $svcList = [];
                foreach ($svcRows as $sr) {
                    $svcList[] = $sr['service_name'] . (!empty($sr['plan_name']) ? " ({$sr['plan_name']})" : "");
                }

                $pStage = (int)$pRow['stage'];
                $groupedDir[$pClientId] = [
                    'client_id'     => $pClientId,
                    'client_name'   => $pRow['client_name'],
                    'mobile'        => $pRow['mobile'],
                    'company_name'  => $pRow['company_name'],
                    'country'       => $pRow['country'] ?? 'EG',
                    'client_domain' => $pRow['client_domain'],
                    'min_end_date'  => $pRow['cycle_end_date'],
                    'min_days_left' => (int)$pRow['days_left'],
                    'services'      => $svcList,
                    'stage'         => $pStage,
                    'notif'         => $pRow,
                ];
            }
        }

        $totalDirectoryCount = count($groupedDir);

        // دالة مطابقة المرحلة
        $matchesStage = function(?int $itStage, ?int $filter): bool {
            if ($filter === null) return true;
            if ($filter === 7) return ($itStage !== null && $itStage >= 0 && $itStage <= 7);
            return ($itStage === $filter);
        };

        // إحصائيات الحالة للمرحلة المحددة حالياً (أو لكافة المراحل)
        $stageFilteredTotal = 0;
        $stageFilteredPending = 0;
        $stageFilteredSent = 0;
        $stageFilteredApproved = 0;

        foreach ($groupedDir as $cId => $it) {
            if ($matchesStage($it['stage'], $stageFilter)) {
                $stageFilteredTotal++;
                $notifSt = $it['notif']['status'] ?? 'not_due';
                if ($notifSt === 'pending_review') $stageFilteredPending++;
                elseif ($notifSt === 'sent') $stageFilteredSent++;
                elseif ($notifSt === 'approved') $stageFilteredApproved++;
            }
        }

        // تصفية القائمة المعروضة حسب المرحلة والحالة المختارة
        $directoryClients = array_values(array_filter($groupedDir, function($it) use ($stageFilter, $statusFilter, $matchesStage) {
            if (!$matchesStage($it['stage'], $stageFilter)) {
                return false;
            }
            if ($statusFilter !== 'all' && $statusFilter !== '') {
                $st = $it['notif']['status'] ?? 'not_due';
                if ($statusFilter === 'sent' && $st !== 'sent') return false;
                if ($statusFilter === 'pending' && $st !== 'pending_review') return false;
                if ($statusFilter === 'approved' && $st !== 'approved') return false;
            }
            return true;
        }));

    } catch (\Throwable $e) {}
}

// 2. بيانات تبويب: معتمدة للإرسال الصباحي (approved)
$approvedItems = [];
if ($activeTab === 'approved') {
    try {
        $stmtApproved = $db->query("
            SELECT rn.*, 
                   c.name as client_name, c.company_name, c.mobile, c.country, c.domain as client_domain,
                   u.username as reviewer_name,
                   DATEDIFF(rn.cycle_end_date, CURDATE()) as days_left,
                   DATE_SUB(rn.cycle_end_date, INTERVAL rn.stage DAY) as scheduled_date
            FROM renewal_notifications rn
            JOIN clients c ON c.id = rn.client_id
            LEFT JOIN users u ON u.id = rn.reviewed_by
            WHERE rn.status = 'approved'
              AND c.status = 1
              AND EXISTS (
                  SELECT 1 FROM client_subscriptions cs
                  WHERE cs.client_id = rn.client_id
                    AND cs.status = 'active'
                    AND cs.end_date = rn.cycle_end_date
              )
            ORDER BY scheduled_date ASC, rn.cycle_end_date ASC
        ");
        $approvedItems = $stmtApproved->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {}
}

// 3. بيانات تبويب: جدول التجديدات المتقدم والبحث (table)
$renewalsTableData = [];
$availableServers = [];
$totalExpectedRevenue = 0;
$totalClientsTable = 0;
$filterDays = 60;
$clientStatus = '1';
$country = '';
$server = '';
$search = '';

if ($activeTab === 'table') {
    $warningDays = (int)getSetting('renewal_warning_days', '60');
    $filterDays   = isset($_GET['days']) ? (int)$_GET['days'] : $warningDays;
    $clientStatus = $_GET['status'] ?? '1';
    $country      = clean($_GET['country'] ?? '');
    $server       = clean($_GET['server'] ?? '');
    $search       = clean($_GET['search'] ?? '');

    try {
        $serversStmt = $db->query("SELECT DISTINCT server_panel FROM clients WHERE server_panel IS NOT NULL AND server_panel != '' ORDER BY server_panel ASC");
        $availableServers = $serversStmt->fetchAll(PDO::FETCH_COLUMN);
    } catch (Exception $e) {}

    $whereT = ["cs.status='active'", "cs.end_date IS NOT NULL", "cs.end_date <= DATE_ADD(CURDATE(), INTERVAL ? DAY)"];
    $paramsT = [$filterDays];

    if ($search !== '') {
        $whereT[] = "(c.name LIKE ? OR c.company_name LIKE ? OR c.mobile LIKE ? OR c.domain LIKE ? OR cs.notes LIKE ? OR cs.plan_name LIKE ?)";
        $s = "%$search%";
        $paramsT = array_merge($paramsT, [$s, $s, $s, $s, $s, $s]);
    }
    if ($clientStatus !== 'all') {
        $whereT[] = "c.status = ?";
        $paramsT[] = (int)$clientStatus;
    }
    if ($country !== '') {
        $whereT[] = "c.country = ?";
        $paramsT[] = $country;
    }
    if ($server !== '') {
        $whereT[] = "c.server_panel = ?";
        $paramsT[] = $server;
    }

    $whereTStr = implode(' AND ', $whereT);
    $stmtT = $db->prepare("
        SELECT cs.*, c.name as client_name, c.mobile, c.company_name, c.country, c.server_panel, c.domain as client_domain,
               s.name as service_name,
               DATEDIFF(cs.end_date, CURDATE()) as days_left
        FROM client_subscriptions cs
        JOIN clients c ON c.id=cs.client_id
        JOIN services s ON s.id=cs.service_id
        WHERE $whereTStr
        ORDER BY cs.end_date ASC
    ");
    $stmtT->execute($paramsT);
    $rawRenewals = $stmtT->fetchAll(PDO::FETCH_ASSOC);

    function calculateSubRenewalPrice(array $sub): float {
        $sid = (int)($sub['service_id'] ?? 0);
        $sName = mb_strtolower($sub['service_name'] ?? '');
        $isDomain = ($sid === 2 || mb_strpos($sName, 'دومين') !== false || mb_strpos($sName, 'domain') !== false);
        $curr = strtoupper(trim($sub['currency'] ?? 'EGP'));
        $isSAR = ($curr === 'SAR');
        if ($isDomain) {
            return $isSAR ? (float)getSetting('renewal_domain_price_sar', 86) : (float)getSetting('renewal_domain_price_egp', 1350);
        }
        return (float)($sub['price'] ?? 0);
    }

    $groupedClients = [];
    foreach ($rawRenewals as $r) {
        $cId = $r['client_id'];
        if (!isset($groupedClients[$cId])) {
            $groupedClients[$cId] = [
                'client_id'     => $cId,
                'name'          => $r['client_name'],
                'mobile'        => $r['mobile'],
                'company_name'  => $r['company_name'],
                'country'       => $r['country'],
                'server_panel'  => $r['server_panel'],
                'client_domain' => $r['client_domain'],
                'total_price'   => 0,
                'currency'      => $r['currency'] ?? 'EGP',
                'min_days_left' => 999999,
                'min_end_date'  => null,
                'subscriptions' => [],
            ];
        }
        $rPrice = calculateSubRenewalPrice($r);
        $r['renewal_price'] = $rPrice;
        $groupedClients[$cId]['total_price'] += $rPrice;
        if ($r['days_left'] < $groupedClients[$cId]['min_days_left']) {
            $groupedClients[$cId]['min_days_left'] = $r['days_left'];
            $groupedClients[$cId]['min_end_date']  = $r['end_date'];
        }
        $groupedClients[$cId]['subscriptions'][] = $r;
    }
    $renewalsTableData = $groupedClients;
    $totalClientsTable = count($groupedClients);
    $totalExpectedRevenue = array_sum(array_column($groupedClients, 'total_price'));

    // ربط حالة آخر إشعار تجديد لكل عميل في الجدول
    if (!empty($renewalsTableData)) {
        try {
            $cIds = array_keys($renewalsTableData);
            $inP = implode(',', array_fill(0, count($cIds), '?'));
            $stmtNotifTable = $db->prepare("
                SELECT rn.* 
                FROM renewal_notifications rn
                WHERE rn.client_id IN ($inP)
                ORDER BY rn.id DESC
            ");
            $stmtNotifTable->execute($cIds);
            $tableNotifs = $stmtNotifTable->fetchAll(PDO::FETCH_ASSOC);
            $tab3NotifMap = [];
            foreach ($tableNotifs as $tn) {
                $k = $tn['client_id'] . '_' . $tn['cycle_end_date'];
                if (!isset($tab3NotifMap[$k])) {
                    $tab3NotifMap[$k] = $tn;
                }
            }
            foreach ($renewalsTableData as $cid => &$cData) {
                $k = $cid . '_' . $cData['min_end_date'];
                $cData['notif'] = $tab3NotifMap[$k] ?? null;
            }
            unset($cData);
        } catch (\Throwable $e) {}
    }
}

// 4. بيانات تبويب: سجل الإرسال والأرشيف (history)
$historyItems = [];
if ($activeTab === 'history') {
    try {
        $stmtHistory = $db->query("
            SELECT rn.*, 
                   c.name as client_name, c.company_name, c.mobile, c.country,
                   u.username as reviewer_name
            FROM renewal_notifications rn
            JOIN clients c ON c.id = rn.client_id
            LEFT JOIN users u ON u.id = rn.reviewed_by
            WHERE rn.status IN ('sent', 'failed', 'skipped')
            ORDER BY COALESCE(rn.sent_at, rn.reviewed_at) DESC
            LIMIT 100
        ");
        $historyItems = $stmtHistory->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {}
}

$depth = 1;
$pageTitle = 'مركز التجديدات الموحد';
$activePage = 'renewals-hub';
require_once INCLUDES_PATH . '/header.php';
?>

<style>
/* ترويسة المركز وبطاقات الإحصائيات */
.hub-banner {
  background: linear-gradient(135deg, #1e3a8a, #0284c7);
  color: #fff;
  border-radius: 14px;
  padding: 22px 26px;
  margin-bottom: 22px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 16px;
  box-shadow: 0 4px 20px rgba(2, 132, 199, 0.15);
}
.hub-title {
  margin: 0;
  font-size: 22px;
  font-weight: 800;
  display: flex;
  align-items: center;
  gap: 10px;
}
.hub-badge-beta {
  background: #facc15;
  color: #854d0e;
  font-size: 11px;
  font-weight: 800;
  padding: 3px 8px;
  border-radius: 6px;
}
.hub-desc {
  margin: 4px 0 0 0;
  font-size: 13px;
  opacity: 0.9;
}
.table-wrapper {
  width: 100% !important;
  overflow-x: auto;
  border-radius: 10px;
  background: var(--bg-card);
  margin-top: 10px;
}
table.data-table {
  width: 100% !important;
  border-collapse: collapse;
  font-size: 13px;
}
table.data-table thead th {
  background: #f8fafc;
  padding: 12px 14px;
  text-align: right;
  font-weight: 700;
  color: var(--text-secondary);
  border-bottom: 2px solid var(--border-color);
  white-space: nowrap;
}
table.data-table tbody td {
  padding: 12px 14px;
  vertical-align: middle;
  border-bottom: 1px solid var(--border-color);
  text-align: right;
}
table.data-table tbody tr:hover {
  background: #f8fbff;
}
.hub-nav-tabs {
  display: flex;
  gap: 8px;
  margin-bottom: 20px;
  border-bottom: 2px solid var(--border-color);
  padding-bottom: 6px;
  overflow-x: auto;
}
.hub-tab-link {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  padding: 10px 18px;
  border-radius: 10px 10px 0 0;
  font-size: 14px;
  font-weight: 700;
  color: var(--text-muted);
  text-decoration: none;
  transition: all 0.2s ease;
  border-bottom: 3px solid transparent;
}
.hub-tab-link:hover {
  color: var(--primary);
  background: rgba(37, 99, 235, 0.05);
}
.hub-tab-link.active {
  color: var(--primary);
  background: var(--bg-card);
  border-bottom-color: var(--primary);
}
.hub-tab-badge {
  padding: 2px 7px;
  border-radius: 20px;
  font-size: 11px;
  font-weight: 800;
}
.hub-stats-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
  gap: 14px;
  margin-bottom: 22px;
}
.hub-stat-card {
  background: var(--bg-card);
  border: 1px solid var(--border-color);
  border-radius: 12px;
  padding: 16px;
  display: flex;
  align-items: center;
  gap: 14px;
}
.hub-stat-icon {
  width: 44px;
  height: 44px;
  border-radius: 10px;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 20px;
}

/* تنسيق كروت المراجعة */
.review-cards-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(360px, 1fr));
  gap: 16px;
}
.review-card {
  background: var(--bg-card);
  border: 1px solid var(--border-color);
  border-radius: 12px;
  overflow: hidden;
  display: flex;
  flex-direction: column;
  transition: transform 0.2s, box-shadow 0.2s;
}
.review-card:hover {
  transform: translateY(-2px);
  box-shadow: 0 6px 18px rgba(0,0,0,0.06);
}
.review-card-header {
  padding: 14px 16px;
  background: rgba(0,0,0,0.02);
  border-bottom: 1px solid var(--border-color);
  display: flex;
  align-items: center;
  justify-content: space-between;
}
.review-card-body {
  padding: 16px;
  flex: 1;
}
.review-card-footer {
  padding: 12px 16px;
  background: rgba(0,0,0,0.015);
  border-top: 1px solid var(--border-color);
  display: flex;
  gap: 8px;
}
.stage-pill {
  padding: 4px 10px;
  border-radius: 6px;
  font-size: 12px;
  font-weight: 800;
}
.stage-60 { background: #dbeafe; color: #1e40af; }
.stage-45 { background: #e0e7ff; color: #3730a3; }
.stage-30 { background: #fef3c7; color: #92400e; }
.stage-15 { background: #ffedd5; color: #9a3412; }
.stage-7, .stage-6, .stage-5, .stage-4, .stage-3, .stage-2, .stage-1, .stage-0  { background: #fee2e2; color: #991b1b; animation: pulse 2s infinite; }

.batch-bar {
  background: var(--bg-card);
  border: 1px solid var(--border-color);
  border-radius: 10px;
  padding: 12px 18px;
  margin-bottom: 16px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 12px;
}

/* نافذة المودال */
.hub-modal {
  display: none;
  position: fixed;
  z-index: 9999;
  left: 0; top: 0;
  width: 100%; height: 100%;
  background: rgba(0,0,0,0.5);
  backdrop-filter: blur(4px);
  align-items: center;
  justify-content: center;
}
.hub-modal.open { display: flex; }
.hub-modal-content {
  background: #ffffff !important;
  border-radius: 16px;
  max-width: 600px;
  width: 92%;
  padding: 0 !important;
  box-shadow: 0 20px 50px rgba(0,0,0,0.3);
  overflow: hidden;
  border: 1px solid rgba(0,0,0,0.1);
}
</style>

<div class="page-header" style="margin-bottom: 16px;">
  <div class="page-title">
    <i class="fas fa-layer-group" style="color: var(--primary);"></i>
    <span>مركز التجديدات الموحد</span>
  </div>
  <div class="page-actions" style="display: flex; gap: 8px;">
    <form method="POST" style="margin: 0;">
      <?= csrfField() ?>
      <input type="hidden" name="action" value="run_check">
      <input type="hidden" name="return_tab" value="<?= e($activeTab) ?>">
      <button type="submit" class="btn btn-outline" style="font-weight: 700;">
        <i class="fas fa-sync-alt"></i> فحص التجديدات الآن
      </button>
    </form>
  </div>
</div>

<?= renderFlash() ?>

<!-- شريط الإحصائيات العامة السريع -->
<div class="hub-stats-grid">
  <div class="hub-stat-card">
    <div class="hub-stat-icon" style="background: rgba(245, 158, 11, 0.15); color: #d97706;">
      <i class="fas fa-clock"></i>
    </div>
    <div>
      <div style="font-size: 12px; color: var(--text-muted); font-weight: 600;">بانتظار المراجعة</div>
      <div style="font-size: 20px; font-weight: 800; color: #d97706;"><?= $pendingCount ?></div>
    </div>
  </div>

  <div class="hub-stat-card">
    <div class="hub-stat-icon" style="background: rgba(16, 185, 129, 0.15); color: #10b981;">
      <i class="fas fa-calendar-check"></i>
    </div>
    <div>
      <div style="font-size: 12px; color: var(--text-muted); font-weight: 600;">معتمدة للإرسال الصباحي</div>
      <div style="font-size: 20px; font-weight: 800; color: #10b981;"><?= $approvedCount ?></div>
    </div>
  </div>

  <div class="hub-stat-card">
    <div class="hub-stat-icon" style="background: rgba(239, 68, 68, 0.15); color: #ef4444;">
      <i class="fas fa-exclamation-triangle"></i>
    </div>
    <div>
      <div style="font-size: 12px; color: var(--text-muted); font-weight: 600;">تجديدات عاجلة (≤ 7 أيام)</div>
      <div style="font-size: 20px; font-weight: 800; color: #ef4444;"><?= $urgent7DaysCount ?></div>
    </div>
  </div>

  <div class="hub-stat-card">
    <div class="hub-stat-icon" style="background: rgba(59, 130, 246, 0.15); color: #3b82f6;">
      <i class="fas fa-paper-plane"></i>
    </div>
    <div>
      <div style="font-size: 12px; color: var(--text-muted); font-weight: 600;">أُرسلت اليوم</div>
      <div style="font-size: 20px; font-weight: 800; color: #3b82f6;"><?= $sentTodayCount ?></div>
    </div>
  </div>
</div>

<!-- شريط التبويبات الموحد -->
<div class="hub-nav-tabs">
  <a href="renewals_hub.php?tab=pending&stage=30&status_filter=pending" class="hub-tab-link <?= $activeTab === 'pending' ? 'active' : '' ?>">
    <i class="fas fa-tasks"></i>
    <span>بانتظار المراجعة والاعتماد</span>
    <span class="hub-tab-badge" style="background: #fef3c7; color: #92400e;"><?= $pendingCount ?></span>
  </a>

  <a href="renewals_hub.php?tab=approved" class="hub-tab-link <?= $activeTab === 'approved' ? 'active' : '' ?>">
    <i class="fas fa-calendar-check"></i>
    <span>معتمدة للإرسال الصباحي</span>
    <span class="hub-tab-badge" style="background: #dcfce7; color: #166534;"><?= $approvedCount ?></span>
  </a>

  <a href="renewals_hub.php?tab=table" class="hub-tab-link <?= $activeTab === 'table' ? 'active' : '' ?>">
    <i class="fas fa-table"></i>
    <span>جدول التجديدات والبحث المتقدم</span>
    <span class="hub-tab-badge" style="background: #e0f2fe; color: #0369a1;">فلاتر شاملة</span>
  </a>

  <a href="renewals_hub.php?tab=history" class="hub-tab-link <?= $activeTab === 'history' ? 'active' : '' ?>">
    <i class="fas fa-history"></i>
    <span>سجل الإرسال والأرشيف</span>
    <?php if ($failedCount > 0): ?>
      <span class="hub-tab-badge" style="background: #fee2e2; color: #991b1b;"><?= $failedCount ?> فشل</span>
    <?php endif; ?>
  </a>
</div>

<!-- ───────────────────────────────────────────────────────────── -->
<!-- محتوى التبويب 1: بانتظار المراجعة ودليل المراحل الدائم -->
<!-- ───────────────────────────────────────────────────────────── -->
<?php if ($activeTab === 'pending'): 
  $pendingList = array_values(array_filter($directoryClients, fn($d) => ($d['notif']['status'] ?? '') === 'pending_review'));
  $sentList    = array_values(array_filter($directoryClients, fn($d) => ($d['notif']['status'] ?? '') === 'sent'));
  $otherList   = array_values(array_filter($directoryClients, fn($d) => ($d['notif']['status'] ?? '') !== 'pending_review'));
  $stageDisplayNames = [
      30 => 'مرحلة 30 يوم',
      15 => 'مرحلة 15 يوم',
      7  => 'مرحلة 7 أيام فأقل (يومي)',
  ];
?>
  <!-- شريط فلترة المراحل (الافتراضي: مرحلة 30 يوم) -->
  <div style="display: flex; gap: 8px; flex-wrap: wrap; margin-bottom: 12px; align-items: center;">
    <span style="font-size: 13px; font-weight: 700; color: var(--text-muted); margin-left: 4px;">
      <i class="fas fa-layer-group"></i> المراحل:
    </span>
    <?php foreach ([30, 15, 7] as $m): ?>
      <a href="renewals_hub.php?tab=pending&stage=<?= $m ?><?= $statusFilter !== '' ? '&status_filter=' . urlencode($statusFilter) : '' ?>" class="btn btn-sm <?= ($stageFilter === $m) ? 'btn-primary' : 'btn-outline' ?>">
        <?= $stageDisplayNames[$m] ?> (<?= $stageCounts[$m] ?? 0 ?>)
      </a>
    <?php endforeach; ?>
    <a href="renewals_hub.php?tab=pending&stage=all<?= $statusFilter !== '' ? '&status_filter=' . urlencode($statusFilter) : '' ?>" class="btn btn-sm <?= ($stageFilter === null) ? 'btn-primary' : 'btn-outline' ?>">
      جميع المراحل (<?= $totalDirectoryCount ?>)
    </a>
  </div>

  <!-- شريط فلترة الحالة داخل المرحلة (الافتراضي: بانتظار المراجعة) -->
  <div style="display: flex; gap: 8px; flex-wrap: wrap; margin-bottom: 18px; align-items: center; background: var(--bg-card, #fff); padding: 10px 14px; border-radius: 10px; border: 1px solid var(--border-color, #e2e8f0);">
    <span style="font-size: 12.5px; font-weight: 700; color: var(--text-muted); margin-left: 4px;">
      <i class="fas fa-filter"></i> حالة الإشعار:
    </span>
    <a href="renewals_hub.php?tab=pending<?= $stageFilter !== null ? '&stage=' . $stageFilter : '&stage=all' ?>&status_filter=pending" 
       class="badge" 
       style="font-size: 12px; padding: 6px 12px; text-decoration: none; cursor: pointer; <?= $statusFilter === 'pending' ? 'background: #f59e0b; color: #fff;' : 'background: #fef3c7; color: #92400e;' ?>">
      ⏳ بانتظار المراجعة (<?= $stageFilteredPending ?>)
    </a>
    <a href="renewals_hub.php?tab=pending<?= $stageFilter !== null ? '&stage=' . $stageFilter : '&stage=all' ?>&status_filter=sent" 
       class="badge" 
       style="font-size: 12px; padding: 6px 12px; text-decoration: none; cursor: pointer; <?= $statusFilter === 'sent' ? 'background: #10b981; color: #fff;' : 'background: #dcfce7; color: #166534;' ?>">
      ✅ تم الإرسال (<?= $stageFilteredSent ?>)
    </a>
    <?php if ($stageFilteredApproved > 0): ?>
      <a href="renewals_hub.php?tab=pending<?= $stageFilter !== null ? '&stage=' . $stageFilter : '&stage=all' ?>&status_filter=approved" 
         class="badge" 
         style="font-size: 12px; padding: 6px 12px; text-decoration: none; cursor: pointer; <?= $statusFilter === 'approved' ? 'background: #0284c7; color: #fff;' : 'background: #e0f2fe; color: #0369a1;' ?>">
        📅 معتمد للجدولة (<?= $stageFilteredApproved ?>)
      </a>
    <?php endif; ?>
    <a href="renewals_hub.php?tab=pending<?= $stageFilter !== null ? '&stage=' . $stageFilter : '&stage=all' ?>&status_filter=all" 
       class="badge" 
       style="font-size: 12px; padding: 6px 12px; text-decoration: none; cursor: pointer; <?= $statusFilter === 'all' ? 'background: #2563eb; color: #fff;' : 'background: #f1f5f9; color: #475569;' ?>">
      الكل (<?= $stageFilteredTotal ?>)
    </a>
  </div>

  <?php if ($statusFilter === 'pending'): ?>
    <?php if (empty($pendingList)): ?>
      <div class="card" style="text-align: center; padding: 48px 24px;">
        <i class="fas fa-check-circle" style="font-size: 48px; color: var(--success); margin-bottom: 12px;"></i>
        <h3 style="margin: 0 0 6px 0;">رائع! لا توجد إشعارات بانتظار المراجعة والاعتماد<?= $stageFilter !== null ? " في " . ($stageDisplayNames[$stageFilter] ?? "مرحلة {$stageFilter} يوم") : "" ?> حالياً</h3>
        <p style="color: var(--text-muted); margin: 0 0 16px 0;">جميع اشتراكات هذه المرحلة تمت مراجعتها وإرسالها، أو لا توجد اشتراكات مستحقة حالياً.</p>
        <div style="display: flex; gap: 10px; justify-content: center; flex-wrap: wrap;">
          <?php if ($pendingCount > 0 && $stageFilter !== null): ?>
            <a href="renewals_hub.php?tab=pending&stage=all&status_filter=pending" class="btn btn-sm btn-warning" style="background: #f59e0b; color: #fff; border-color: #f59e0b; font-weight: 700;">
              <i class="fas fa-clock"></i> يوجد (<?= $pendingCount ?>) إشعار بانتظار المراجعة في مراحل أخرى — عرض الكل
            </a>
          <?php endif; ?>
          <?php if ($stageFilteredSent > 0): ?>
            <a href="renewals_hub.php?tab=pending<?= $stageFilter !== null ? '&stage=' . $stageFilter : '&stage=all' ?>&status_filter=sent" class="btn btn-sm btn-outline" style="color: #10b981; border-color: #10b981; font-weight: 600;">
              <i class="fas fa-table"></i> استعراض جدول العملاء الذين تم إرسال رسائلهم (<?= $stageFilteredSent ?> عميل)
            </a>
          <?php endif; ?>
        </div>
      </div>
    <?php else: ?>
      <!-- بطاقات المراجعة والاعتماد الفوري -->
      <form id="bulkForm" method="POST" action="renewals_hub.php?tab=pending&stage=<?= $stageFilter !== null ? $stageFilter : 'all' ?>&status_filter=<?= urlencode($statusFilter) ?>">
        <?= csrfField() ?>
        <div class="batch-bar" style="margin-bottom: 16px;">
          <div style="display: flex; align-items: center; gap: 10px;">
            <label style="display: flex; align-items: center; gap: 6px; cursor: pointer; font-weight: 700; margin: 0;">
              <input type="checkbox" id="selectAllReviews" onclick="toggleSelectAllReviews(this)">
              <span>تحديد الكل</span>
            </label>
            <span style="font-size: 13px; color: var(--text-muted);">(المحدد: <strong id="selectedReviewsCount">0</strong>)</span>
          </div>

          <div style="display: flex; gap: 8px;">
            <button type="submit" name="action" value="bulk_approve" class="btn btn-sm btn-primary" id="bulkApproveBtn" disabled onclick="return confirm('هل أنت متأكد من اعتماد ونقل المحدد للإرسال الصباحي المجدول؟')">
              <i class="fas fa-calendar-check"></i> اعتماد للجدولة الصباحية
            </button>
            <button type="submit" name="action" value="bulk_send" class="btn btn-sm btn-success" id="bulkSendBtn" disabled onclick="return confirm('تحذير: هل أنت متأكد من إرسال رسائل الواتساب للمحددين فوراً الآن؟')">
              <i class="fab fa-whatsapp"></i> إرسال الآن مباشرة
            </button>
          </div>
        </div>

        <div class="review-cards-grid">
          <?php foreach ($pendingList as $item): 
            $notif = $item['notif'];
            $stage = (int)($item['stage'] ?? 30);
            $stageClass = 'stage-' . $stage;
          ?>
            <div class="review-card" style="border-top: 3px solid #f59e0b;">
              <div class="review-card-header">
                <div style="display: flex; align-items: center; gap: 8px;">
                  <input type="checkbox" name="selected_ids[]" value="<?= $notif['id'] ?>" class="review-item-checkbox" onchange="updateReviewSelectionCount()">
                  <div>
                    <div style="display: flex; align-items: center; gap: 6px;">
                      <?= getCountryFlagSvg($item['country'] ?? 'EG', 18, 13) ?>
                      <strong style="font-size: 14.5px;"><?= e($item['client_name']) ?></strong>
                    </div>
                    <?php if (!empty($item['company_name'])): ?>
                      <div style="font-size: 11px; color: var(--text-muted); margin-top: 2px;"><?= e($item['company_name']) ?></div>
                    <?php endif; ?>
                  </div>
                </div>
                <span class="stage-pill <?= $stageClass ?>"><?= e(formatRenewalStageLabel($stage)) ?></span>
              </div>

              <div class="review-card-body">
                <div style="font-size: 12px; color: var(--text-muted); margin-bottom: 8px; display: flex; justify-content: space-between; flex-wrap: wrap; gap: 4px;">
                  <span>📱 <?= e($item['mobile']) ?></span>
                  <span>📅 ينتهي: <strong><?= e($item['min_end_date']) ?></strong> (<?= $item['min_days_left'] < 0 ? 'منتهي منذ ' . abs($item['min_days_left']) . ' يوم' : ($item['min_days_left'] === 0 ? 'ينتهي اليوم' : 'متبقي ' . $item['min_days_left'] . ' يوم') ?>)</span>
                </div>

                <?php if (!empty($item['services'])): ?>
                  <div style="font-size: 11.5px; margin-bottom: 10px; background: rgba(0,0,0,0.02); padding: 6px 10px; border-radius: 6px;">
                    <strong style="color: var(--text-muted);">الاشتراكات:</strong>
                    <span><?= e(implode(' + ', $item['services'])) ?></span>
                  </div>
                <?php endif; ?>

                <label style="font-size: 12px; font-weight: 700; color: var(--text-muted); margin-bottom: 4px; display: block;">
                  نص الرسالة المخصص للعميل:
                </label>
                <textarea name="message_<?= $notif['id'] ?>" class="form-control" style="font-size: 12.5px; height: 120px; resize: vertical; line-height: 1.5; font-family: inherit;"><?= e($notif['message'] ?? '') ?></textarea>
              </div>

              <div class="review-card-footer">
                <button type="button" class="btn btn-sm btn-success" style="flex: 1;" onclick="sendSingleFromCard(<?= $notif['id'] ?>, this)">
                  <i class="fab fa-whatsapp"></i> إرسال الآن
                </button>
                <button type="button" class="btn btn-sm btn-outline" style="flex: 1;" onclick="approveSingleFromCard(<?= $notif['id'] ?>, this)">
                  <i class="fas fa-check"></i> اعتماد للجدولة
                </button>
                <button type="button" class="btn btn-sm btn-outline" style="color: var(--danger); border-color: var(--danger);" onclick="skipSingleFromCard(<?= $notif['id'] ?>)" title="تخطي العميل لهذه المرحلة">
                  <i class="fas fa-times"></i>
                </button>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      </form>
    <?php endif; ?>

  <?php elseif ($statusFilter === 'sent'): ?>
    <?php if (empty($sentList)): ?>
      <div class="card" style="text-align: center; padding: 48px 24px;">
        <i class="fas fa-inbox" style="font-size: 48px; color: var(--text-muted); opacity: 0.5; margin-bottom: 12px;"></i>
        <h3 style="margin: 0 0 6px 0;">لا توجد رسائل مرسلة في هذه المرحلة حتى الآن</h3>
        <p style="color: var(--text-muted); margin: 0;">لم يتم إرسال أي إشعار تجديد للعملاء في هذا النطاق الزمني بعد.</p>
      </div>
    <?php else: ?>
      <!-- جدول منظم ومريح للعملاء الذين تم إرسال رسائلهم -->
      <div class="card">
        <div class="table-wrapper">
          <table class="data-table">
            <thead>
              <tr>
                <th style="width: 40px;">#</th>
                <th>العميل</th>
                <th>النطاق والاشتراكات</th>
                <th>المرحلة وتاريخ الانتهاء</th>
                <th>تاريخ الإرسال</th>
                <th>الرسالة</th>
                <th>الإجراء السريع</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($sentList as $idx => $item): 
                $notif = $item['notif'];
                $stage = (int)($item['stage'] ?? 30);
                $stageClass = 'stage-' . $stage;
              ?>
                <tr>
                  <td><span style="color: var(--text-muted); font-size: 12px;"><?= $idx + 1 ?></span></td>
                  <td>
                    <div style="display: flex; align-items: center; gap: 6px;">
                      <?= getCountryFlagSvg($item['country'] ?? 'EG', 18, 13) ?>
                      <strong><?= e($item['client_name']) ?></strong>
                    </div>
                    <?php if (!empty($item['company_name'])): ?>
                      <div style="font-size: 11px; color: var(--text-muted);"><?= e($item['company_name']) ?></div>
                    <?php endif; ?>
                    <div style="font-size: 11px; color: var(--text-muted); direction: ltr; text-align: right;"><?= e($item['mobile']) ?></div>
                  </td>
                  <td>
                    <?php if (!empty($item['client_domain'])): ?>
                      <div><code><?= e($item['client_domain']) ?></code></div>
                    <?php endif; ?>
                    <div style="margin-top: 3px;">
                      <?php foreach ($item['services'] as $svc): ?>
                        <span class="badge" style="font-size: 10.5px; margin-bottom: 2px;"><?= e($svc) ?></span>
                      <?php endforeach; ?>
                    </div>
                  </td>
                  <td>
                    <span class="stage-pill <?= $stageClass ?>" style="font-size: 11px;"><?= e(formatRenewalStageLabel($stage)) ?></span>
                    <div style="font-size: 12px; margin-top: 4px;"><strong><?= e($item['min_end_date']) ?></strong></div>
                    <div style="font-size: 11px; color: <?= $item['min_days_left'] <= 7 ? 'var(--danger)' : 'var(--text-muted)' ?>;">
                      متبقي <?= $item['min_days_left'] ?> يوم
                    </div>
                  </td>
                  <td>
                    <span class="badge badge-success" style="font-size: 11.5px; padding: 5px 9px; display: inline-flex; align-items: center; gap: 5px;">
                      <i class="fas fa-check-circle"></i> تم الإرسال
                    </span>
                    <div style="font-size: 11px; color: #15803d; margin-top: 4px;">
                      <i class="fas fa-clock"></i> <?= !empty($notif['sent_at']) ? e($notif['sent_at']) : 'عبر الواتساب' ?>
                    </div>
                  </td>
                  <td>
                    <?php if (!empty($notif['message'])): ?>
                      <button type="button" class="btn btn-sm btn-outline" style="border-color: #86efac; color: #166534; font-size: 11px; padding: 4px 8px; white-space: nowrap;" data-msg="<?= htmlspecialchars($notif['message'], ENT_QUOTES, 'UTF-8') ?>" onclick="openHubMessageModal(this.getAttribute('data-msg'))">
                        <i class="fas fa-eye"></i> عرض الرسالة
                      </button>
                    <?php else: ?>
                      <span style="color: var(--text-muted); font-size: 11px;">—</span>
                    <?php endif; ?>
                  </td>
                  <td>
                    <a href="https://wa.me/<?= preg_replace('/\D/', '', $item['mobile']) ?>" target="_blank" class="btn btn-sm btn-outline" style="color: #10b981; border-color: #10b981; font-size: 11.5px; white-space: nowrap;">
                      <i class="fab fa-whatsapp"></i> فتح شات
                    </a>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
    <?php endif; ?>

  <?php else: // 'all' أو 'approved' ?>
    <!-- في حالة عرض الكل: عرض ما هو بانتظار المراجعة بالأعلى كبطاقات، وباقي العملاء في جدول منظم أدناه -->
    <?php if (!empty($pendingList)): ?>
      <div style="margin-bottom: 20px;">
        <h4 style="margin: 0 0 10px 0; color: #b45309; display: flex; align-items: center; gap: 6px;">
          <i class="fas fa-clock"></i> إشعارات مستحقة بانتظار المراجعة والاعتماد (<?= count($pendingList) ?>)
        </h4>
        <form id="bulkForm" method="POST" action="renewals_hub.php?tab=pending&stage=<?= $stageFilter !== null ? $stageFilter : 'all' ?>&status_filter=<?= urlencode($statusFilter) ?>">
          <?= csrfField() ?>
          <div class="batch-bar" style="margin-bottom: 14px;">
            <div style="display: flex; align-items: center; gap: 10px;">
              <label style="display: flex; align-items: center; gap: 6px; cursor: pointer; font-weight: 700; margin: 0;">
                <input type="checkbox" id="selectAllReviews" onclick="toggleSelectAllReviews(this)">
                <span>تحديد الكل</span>
              </label>
              <span style="font-size: 13px; color: var(--text-muted);">(المحدد: <strong id="selectedReviewsCount">0</strong>)</span>
            </div>
            <div style="display: flex; gap: 8px;">
              <button type="submit" name="action" value="bulk_approve" class="btn btn-sm btn-primary" id="bulkApproveBtn" disabled onclick="return confirm('اعتماد ونقل المحدد للإرسال الصباحي؟')">
                <i class="fas fa-calendar-check"></i> اعتماد للجدولة
              </button>
              <button type="submit" name="action" value="bulk_send" class="btn btn-sm btn-success" id="bulkSendBtn" disabled onclick="return confirm('إرسال الآن مباشرة عبر الواتساب؟')">
                <i class="fab fa-whatsapp"></i> إرسال الآن
              </button>
            </div>
          </div>
          <div class="review-cards-grid">
            <?php foreach ($pendingList as $item): 
              $notif = $item['notif'];
              $stage = (int)($item['stage'] ?? 30);
              $stageClass = 'stage-' . $stage;
            ?>
              <div class="review-card" style="border-top: 3px solid #f59e0b;">
                <div class="review-card-header">
                  <div style="display: flex; align-items: center; gap: 8px;">
                    <input type="checkbox" name="selected_ids[]" value="<?= $notif['id'] ?>" class="review-item-checkbox" onchange="updateReviewSelectionCount()">
                    <div>
                      <div style="display: flex; align-items: center; gap: 6px;">
                        <?= getCountryFlagSvg($item['country'] ?? 'EG', 18, 13) ?>
                        <strong style="font-size: 14.5px;"><?= e($item['client_name']) ?></strong>
                      </div>
                    </div>
                  </div>
                  <span class="stage-pill <?= $stageClass ?>"><?= e(formatRenewalStageLabel($stage)) ?></span>
                </div>
                <div class="review-card-body">
                  <div style="font-size: 12px; color: var(--text-muted); margin-bottom: 8px;">
                    📱 <?= e($item['mobile']) ?> | 📅 ينتهي: <strong><?= e($item['min_end_date']) ?></strong> (متبقي <?= $item['min_days_left'] ?> يوم)
                  </div>
                  <textarea name="message_<?= $notif['id'] ?>" class="form-control" style="font-size: 12px; height: 90px;"><?= e($notif['message'] ?? '') ?></textarea>
                </div>
                <div class="review-card-footer">
                  <button type="button" class="btn btn-sm btn-success" style="flex: 1;" onclick="sendSingleFromCard(<?= $notif['id'] ?>, this)">
                    <i class="fab fa-whatsapp"></i> إرسال الآن
                  </button>
                  <button type="button" class="btn btn-sm btn-outline" style="flex: 1;" onclick="approveSingleFromCard(<?= $notif['id'] ?>, this)">
                    <i class="fas fa-check"></i> اعتماد
                  </button>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        </form>
      </div>
    <?php endif; ?>

    <?php if (empty($otherList) && empty($pendingList)): ?>
      <div class="card" style="text-align: center; padding: 48px 24px;">
        <i class="fas fa-info-circle" style="font-size: 48px; color: var(--text-muted); opacity: 0.6; margin-bottom: 12px;"></i>
        <h3 style="margin: 0 0 6px 0;">لا توجد اشتراكات في هذه المرحلة حالياً</h3>
        <p style="color: var(--text-muted); margin: 0;">لا توجد اشتراكات نشطة تنتهي خلال هذا النطاق الزمني المحدد.</p>
      </div>
    <?php elseif (!empty($otherList)): ?>
      <!-- جدول باقي العملاء (المرسلين / المعتمدين / قيد المتابعة) -->
      <div class="card">
        <div class="table-wrapper">
          <table class="data-table">
            <thead>
              <tr>
                <th style="width: 40px;">#</th>
                <th>العميل</th>
                <th>النطاق والاشتراكات</th>
                <th>المرحلة وتاريخ الانتهاء</th>
                <th>حالة إشعار التجديد</th>
                <th>الرسالة</th>
                <th>الإجراء السريع</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($otherList as $idx => $item): 
                $notif = $item['notif'];
                $notifStatus = $notif['status'] ?? 'not_due';
                $stage = (int)($item['stage'] ?? 30);
                $stageClass = 'stage-' . $stage;
              ?>
                <tr>
                  <td><span style="color: var(--text-muted); font-size: 12px;"><?= $idx + 1 ?></span></td>
                  <td>
                    <div style="display: flex; align-items: center; gap: 6px;">
                      <?= getCountryFlagSvg($item['country'] ?? 'EG', 18, 13) ?>
                      <strong><?= e($item['client_name']) ?></strong>
                    </div>
                    <?php if (!empty($item['company_name'])): ?>
                      <div style="font-size: 11px; color: var(--text-muted);"><?= e($item['company_name']) ?></div>
                    <?php endif; ?>
                    <div style="font-size: 11px; color: var(--text-muted); direction: ltr; text-align: right;"><?= e($item['mobile']) ?></div>
                  </td>
                  <td>
                    <?php if (!empty($item['client_domain'])): ?>
                      <div><code><?= e($item['client_domain']) ?></code></div>
                    <?php endif; ?>
                    <div style="margin-top: 3px;">
                      <?php foreach ($item['services'] as $svc): ?>
                        <span class="badge" style="font-size: 10.5px; margin-bottom: 2px;"><?= e($svc) ?></span>
                      <?php endforeach; ?>
                    </div>
                  </td>
                  <td>
                    <span class="stage-pill <?= $stageClass ?>" style="font-size: 11px;"><?= e(formatRenewalStageLabel($stage)) ?></span>
                    <div style="font-size: 12px; margin-top: 4px;"><strong><?= e($item['min_end_date']) ?></strong></div>
                    <div style="font-size: 11px; color: <?= $item['min_days_left'] <= 7 ? 'var(--danger)' : 'var(--text-muted)' ?>;">
                      متبقي <?= $item['min_days_left'] ?> يوم
                    </div>
                  </td>
                  <td>
                    <?php if ($notifStatus === 'sent'): ?>
                      <span class="badge badge-success" style="font-size: 11.5px; padding: 5px 9px; display: inline-flex; align-items: center; gap: 5px;">
                        <i class="fas fa-check-circle"></i> تم الإرسال
                      </span>
                      <div style="font-size: 11px; color: #15803d; margin-top: 4px;">
                        <i class="fas fa-clock"></i> <?= !empty($notif['sent_at']) ? e($notif['sent_at']) : 'عبر الواتساب' ?>
                      </div>
                    <?php elseif ($notifStatus === 'approved'): ?>
                      <span class="badge" style="background: #e0f2fe; color: #0369a1; font-size: 11.5px; padding: 5px 9px;">
                        <i class="fas fa-calendar-check"></i> معتمد للجدولة
                      </span>
                    <?php elseif ($notifStatus === 'skipped'): ?>
                      <span class="badge" style="background: #f1f5f9; color: #64748b; font-size: 11.5px; padding: 5px 9px;">
                        <i class="fas fa-forward"></i> تم التخطي
                      </span>
                    <?php else: ?>
                      <span style="font-size: 11.5px; color: var(--text-muted);">
                        <i class="fas fa-hourglass-start"></i> قيد المتابعة
                      </span>
                    <?php endif; ?>
                  </td>
                  <td>
                    <?php if (!empty($notif['message'])): ?>
                      <button type="button" class="btn btn-sm btn-outline" style="border-color: #86efac; color: #166534; font-size: 11px; padding: 4px 8px; white-space: nowrap;" data-msg="<?= htmlspecialchars($notif['message'], ENT_QUOTES, 'UTF-8') ?>" onclick="openHubMessageModal(this.getAttribute('data-msg'))">
                        <i class="fas fa-eye"></i> عرض الرسالة
                      </button>
                    <?php else: ?>
                      <span style="color: var(--text-muted); font-size: 11px;">—</span>
                    <?php endif; ?>
                  </td>
                  <td style="white-space: nowrap;">
                    <?php if ($notifStatus === 'approved' && !empty($notif['id'])): ?>
                      <form method="POST" style="margin: 0; display: inline;">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="send_single">
                        <input type="hidden" name="return_tab" value="pending">
                        <input type="hidden" name="return_stage" value="<?= $stageFilter !== null ? $stageFilter : 'all' ?>">
                        <input type="hidden" name="return_status_filter" value="<?= e($statusFilter) ?>">
                        <input type="hidden" name="notification_id" value="<?= $notif['id'] ?>">
                        <button type="submit" class="btn btn-sm btn-success" onclick="return confirm('إرسال الآن مباشرة عبر الواتساب؟')" title="إرسال فوري الآن">
                          <i class="fab fa-whatsapp"></i> إرسال
                        </button>
                      </form>
                    <?php endif; ?>
                    <a href="https://wa.me/<?= preg_replace('/\D/', '', $item['mobile']) ?>" target="_blank" class="btn btn-sm btn-outline" style="color: #10b981; border-color: #10b981; font-size: 11.5px;">
                      <i class="fab fa-whatsapp"></i> فتح شات
                    </a>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
    <?php endif; ?>
  <?php endif; ?>

<!-- ───────────────────────────────────────────────────────────── -->
<!-- محتوى التبويب 2: معتمدة للإرسال الصباحي -->
<!-- ───────────────────────────────────────────────────────────── -->
<?php elseif ($activeTab === 'approved'): 
  $todayStr = date('Y-m-d');
  $dueTodayList = array_filter($approvedItems, fn($a) => ($a['scheduled_date'] ?? '9999-99-99') <= $todayStr);
  $dueCount = count($dueTodayList);
  $futureCount = count($approvedItems) - $dueCount;
?>
  <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 16px; flex-wrap: wrap; gap: 12px;">
    <div>
      <h3 style="margin: 0; display: flex; align-items: center; gap: 8px;">
        <span>الرسائل المعتمدة الجاهزة (<?= count($approvedItems) ?>)</span>
        <?php if ($dueCount > 0): ?>
          <span class="badge badge-success" style="font-size: 12px;"><?= $dueCount ?> مستحق للإرسال اليوم</span>
        <?php else: ?>
          <span class="badge" style="background: #e0f2fe; color: #0369a1; font-size: 12px;">جميع العملاء مجدولون لمواعيد مراحلهم القادمة</span>
        <?php endif; ?>
      </h3>
      <p style="margin: 4px 0 0 0; font-size: 12.5px; color: var(--text-muted);">
        الكرون جوب الصباحي يرسل <strong>فقط من حان موعد مرحلته اليوم</strong>. يتم الاعتماد مرة واحدة عند 30 يوماً، ثم يُرسل تلقائياً عند (15 يوماً، ويومياً من 7 أيام وحتى يوم الانتهاء نفسه).
      </p>
    </div>

    <?php if (!empty($approvedItems) && $dueCount > 0): ?>
      <form method="POST" onsubmit="return confirm('إرسال الرسائل المستحقة لليوم فقط (<?= $dueCount ?> عميل) الآن عبر الواتساب؟')">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="send_all_approved">
        <input type="hidden" name="return_tab" value="approved">
        <button type="submit" class="btn btn-success" style="font-weight: 700;">
          <i class="fab fa-whatsapp"></i> إرسال المستحقين لليوم (<?= $dueCount ?>)
        </button>
      </form>
    <?php endif; ?>
  </div>

  <?php if (empty($approvedItems)): ?>
    <div class="card" style="text-align: center; padding: 48px 24px;">
      <i class="fas fa-inbox" style="font-size: 48px; color: var(--text-muted); opacity: 0.5; margin-bottom: 12px;"></i>
      <h3 style="margin: 0 0 6px 0;">لا توجد رسائل معتمدة حالياً</h3>
      <p style="color: var(--text-muted); margin: 0;">يمكنك مراجعة الرسائل المستحقة واعتمادها من تبويب "بانتظار المراجعة والاعتماد".</p>
    </div>
  <?php else: ?>
    <div class="card">
      <div class="table-wrapper">
        <table class="data-table">
          <thead>
            <tr>
              <th>العميل</th>
              <th>الهاتف</th>
              <th>المرحلة</th>
              <th>تاريخ الانتهاء</th>
              <th>موعد الإرسال المجدول</th>
              <th>نص الرسالة</th>
              <th>اعتمد بواسطة</th>
              <th>الإجراء</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($approvedItems as $app): 
              $isDue = (($app['scheduled_date'] ?? '9999-99-99') <= $todayStr);
              $daysUntil = (int)(new DateTime($todayStr))->diff(new DateTime($app['scheduled_date'] ?? $todayStr))->format('%r%a');
            ?>
              <tr>
                <td>
                  <div style="display: flex; align-items: center; gap: 6px;">
                    <?= getCountryFlagSvg($app['country'] ?? 'EG', 18, 13) ?>
                    <strong><?= e($app['client_name']) ?></strong>
                  </div>
                  <?php if (!empty($app['company_name'])): ?>
                    <div style="font-size: 11px; color: var(--text-muted); margin-top: 2px;"><?= e($app['company_name']) ?></div>
                  <?php endif; ?>
                </td>
                <td><span dir="ltr"><?= e($app['mobile']) ?></span></td>
                <td>
                  <span class="stage-pill stage-<?= $app['stage'] ?>"><?= e(formatRenewalStageLabel((int)$app['stage'])) ?></span>
                  <div style="font-size: 11px; color: var(--text-muted); margin-top: 2px;">متبقي <?= $app['days_left'] ?> يوم</div>
                </td>
                <td><?= e($app['cycle_end_date']) ?></td>
                <td>
                  <?php if ($isDue): ?>
                    <span class="badge badge-success" style="font-size: 11.5px; padding: 4px 8px;">
                      <i class="fas fa-check-circle"></i> مستحق للإرسال الصباحي اليوم
                    </span>
                  <?php else: ?>
                    <div>
                      <strong style="color: #0369a1; font-size: 12px;"><i class="fas fa-calendar-alt"></i> <?= e($app['scheduled_date']) ?></strong>
                      <div style="font-size: 11px; color: var(--text-muted);">
                        عند بلوغ <?= $app['stage'] ?> يوم (متبقي <?= $daysUntil ?> يوم)
                      </div>
                    </div>
                  <?php endif; ?>
                </td>
                <td>
                  <button type="button" class="btn btn-sm btn-outline" data-msg="<?= htmlspecialchars($app['message'], ENT_QUOTES, 'UTF-8') ?>" onclick="openHubMessageModal(this.getAttribute('data-msg'))">
                    <i class="fas fa-eye"></i> عرض الرسالة
                  </button>
                </td>
                <td><span style="font-size: 12px; color: var(--text-muted);"><?= e($app['reviewer_name'] ?? 'الأدمن') ?></span></td>
                <td style="white-space: nowrap;">
                  <form method="POST" style="margin: 0; display: inline;">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="send_single">
                    <input type="hidden" name="return_tab" value="approved">
                    <input type="hidden" name="notification_id" value="<?= $app['id'] ?>">
                    <button type="submit" class="btn btn-sm btn-success" onclick="return confirm('إرسال الآن مباشرة عبر الواتساب؟')" title="إرسال فوري الآن">
                      <i class="fab fa-whatsapp"></i> إرسال الآن
                    </button>
                  </form>
                  <form method="POST" style="margin: 0; display: inline;" onsubmit="return confirm('إعادة هذا الإشعار إلى قائمة بانتظار المراجعة؟')">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="revert_to_pending">
                    <input type="hidden" name="return_tab" value="approved">
                    <input type="hidden" name="notification_id" value="<?= $app['id'] ?>">
                    <button type="submit" class="btn btn-sm btn-outline" title="إعادة للمراجعة">
                      <i class="fas fa-undo"></i>
                    </button>
                  </form>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  <?php endif; ?>

<!-- ───────────────────────────────────────────────────────────── -->
<!-- محتوى التبويب 3: جدول التجديدات والبحث المتقدم -->
<!-- ───────────────────────────────────────────────────────────── -->
<?php elseif ($activeTab === 'table'): ?>
  <!-- نموذج الفلترة والبحث -->
  <div class="card" style="margin-bottom: 16px;">
    <form method="GET" action="renewals_hub.php" style="margin: 0;">
      <input type="hidden" name="tab" value="table">
      <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 12px; align-items: end;">
        <div>
          <label style="font-size: 12px; font-weight: 700;">البحث</label>
          <input type="text" name="search" class="form-control" placeholder="اسم، هاتف، دومين..." value="<?= e($search) ?>">
        </div>

        <div>
          <label style="font-size: 12px; font-weight: 700;">تنبيه التجديد (خلال)</label>
          <select name="days" class="form-control">
            <?php foreach ([7, 15, 30, 45, 60, 90, 120] as $d): ?>
              <option value="<?= $d ?>" <?= $filterDays == $d ? 'selected' : '' ?>><?= $d ?> يوم</option>
            <?php endforeach; ?>
          </select>
        </div>

        <div>
          <label style="font-size: 12px; font-weight: 700;">السيرفر</label>
          <select name="server" class="form-control">
            <option value="">جميع السيرفرات</option>
            <?php foreach ($availableServers as $s): ?>
              <option value="<?= e($s) ?>" <?= $server === $s ? 'selected' : '' ?>><?= e($s) ?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <div>
          <label style="font-size: 12px; font-weight: 700;">الدولة</label>
          <select name="country" class="form-control">
            <option value="">كل الدول</option>
            <?php foreach (getSupportedCountries() as $cCode => $cInfo): ?>
              <option value="<?= $cCode ?>" <?= $country === $cCode ? 'selected' : '' ?>>
                <?= $cInfo['flag'] ?> <?= e($cInfo['name']) ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>

        <div>
          <button type="submit" class="btn btn-primary" style="width: 100%;">
            <i class="fas fa-filter"></i> تطبيق الفلترة
          </button>
        </div>
      </div>
    </form>
  </div>

  <!-- ملخص الفلترة -->
  <div style="display: flex; gap: 12px; margin-bottom: 14px; font-size: 13px; color: var(--text-muted);">
    <span>إجمالي العملاء المستحقين: <strong><?= $totalClientsTable ?></strong></span>
    <span>•</span>
    <span>إجمالي الإيرادات المتوقعة: <strong style="color: var(--success);"><?= number_format($totalExpectedRevenue) ?> ج.م / ر.س</strong></span>
  </div>

  <div class="card">
    <div class="table-wrapper">
      <table class="data-table">
        <thead>
          <tr>
            <th>العميل</th>
            <th>النطاق والسيرفر</th>
            <th>الخدمات المستحقة</th>
            <th>أقرب انتهاء</th>
            <th>المبلغ المتوقع</th>
            <th>حالة إشعار التجديد</th>
            <th>الإجراء السريع</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($renewalsTableData)): ?>
            <tr>
              <td colspan="7" style="text-align: center; padding: 40px; color: var(--text-muted);">
                لا توجد اشتراكات تنتهي خلال الفترة المحددة.
              </td>
            </tr>
          <?php else: ?>
            <?php foreach ($renewalsTableData as $c): ?>
              <tr>
                <td>
                  <div style="display: flex; align-items: center; gap: 6px;">
                    <?= getCountryFlagSvg($c['country'] ?? 'EG', 18, 13) ?>
                    <strong><?= e($c['name']) ?></strong>
                  </div>
                  <div style="font-size: 11px; color: var(--text-muted);"><?= e($c['mobile']) ?></div>
                </td>
                <td>
                  <div><code><?= e($c['client_domain'] ?: '—') ?></code></div>
                  <div style="font-size: 11px; color: var(--text-muted);"><?= e($c['server_panel'] ?: '—') ?></div>
                </td>
                <td>
                  <?php foreach ($c['subscriptions'] as $sub): ?>
                    <span class="badge" style="font-size: 11px; margin-bottom: 2px;">
                      <?= e($sub['service_name']) ?> <?= !empty($sub['plan_name']) ? '(' . e($sub['plan_name']) . ')' : '' ?>
                    </span>
                  <?php endforeach; ?>
                </td>
                <td>
                  <strong><?= e($c['min_end_date']) ?></strong>
                  <div style="font-size: 11px; color: <?= $c['min_days_left'] <= 7 ? 'var(--danger)' : 'var(--text-muted)' ?>;">
                    متبقي <?= $c['min_days_left'] ?> يوم
                  </div>
                </td>
                <td>
                  <strong style="color: var(--primary);"><?= number_format($c['total_price']) ?> <?= e($c['currency']) ?></strong>
                </td>
                <td>
                  <?php 
                    $tNotif = $c['notif'] ?? null;
                    $tStatus = $tNotif['status'] ?? null;
                  ?>
                  <?php if ($tStatus === 'sent'): ?>
                    <div style="display: flex; flex-direction: column; gap: 4px; align-items: flex-start;">
                      <span class="badge badge-success" style="font-size: 11px; padding: 4px 8px; display: inline-flex; align-items: center; gap: 4px;">
                        <i class="fas fa-check-circle"></i> تم الإرسال (<?= e(formatRenewalStageLabel((int)($tNotif['stage'] ?? 0))) ?>)
                      </span>
                      <?php if (!empty($tNotif['message'])): ?>
                        <button type="button" class="btn btn-sm btn-outline" style="padding: 2px 6px; font-size: 10.5px; border-color: #86efac; color: #166534;" data-msg="<?= htmlspecialchars($tNotif['message'], ENT_QUOTES, 'UTF-8') ?>" onclick="openHubMessageModal(this.getAttribute('data-msg'))">
                          <i class="fas fa-eye"></i> عرض الرسالة
                        </button>
                      <?php endif; ?>
                    </div>
                  <?php elseif ($tStatus === 'approved'): ?>
                    <span class="badge" style="background: #e0f2fe; color: #0369a1; font-size: 11px; padding: 4px 8px;">
                      <i class="fas fa-calendar-check"></i> معتمد للجدولة
                    </span>
                  <?php elseif ($tStatus === 'pending_review'): ?>
                    <span class="badge badge-warning" style="font-size: 11px; padding: 4px 8px;">
                      <i class="fas fa-clock"></i> بانتظار الاعتماد
                    </span>
                  <?php elseif ($tStatus === 'skipped'): ?>
                    <span class="badge" style="background: #f1f5f9; color: #64748b; font-size: 11px; padding: 4px 8px;">
                      <i class="fas fa-forward"></i> تم التخطي
                    </span>
                  <?php else: ?>
                    <span style="font-size: 11.5px; color: var(--text-muted);">
                      <i class="fas fa-hourglass-start"></i> لم يُرسل بعد
                    </span>
                  <?php endif; ?>
                </td>
                <td>
                  <a href="https://wa.me/<?= preg_replace('/\D/', '', $c['mobile']) ?>" target="_blank" class="btn btn-sm btn-outline" style="color: #10b981; border-color: #10b981;">
                    <i class="fab fa-whatsapp"></i> فتح شات
                  </a>
                </td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>

<!-- ───────────────────────────────────────────────────────────── -->
<!-- محتوى التبويب 4: سجل الإرسال والأرشيف -->
<!-- ───────────────────────────────────────────────────────────── -->
<?php elseif ($activeTab === 'history'): ?>
  <div class="card">
    <div class="table-wrapper">
      <table class="data-table">
        <thead>
          <tr>
            <th>التاريخ والوقت</th>
            <th>العميل</th>
            <th>الهاتف</th>
            <th>المرحلة</th>
            <th>الحالة</th>
            <th>الرسالة</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($historyItems)): ?>
            <tr>
              <td colspan="6" style="text-align: center; padding: 40px; color: var(--text-muted);">
                لا يوجد سجل إرسال سابق حتى الآن.
              </td>
            </tr>
          <?php else: ?>
            <?php foreach ($historyItems as $h): ?>
              <tr>
                <td><?= e($h['sent_at'] ?? $h['reviewed_at']) ?></td>
                <td>
                  <div style="display: flex; align-items: center; gap: 6px;">
                    <?= getCountryFlagSvg($h['country'] ?? 'EG', 18, 13) ?>
                    <strong><?= e($h['client_name']) ?></strong>
                  </div>
                  <?php if (!empty($h['company_name'])): ?>
                    <div style="font-size: 11px; color: var(--text-muted); margin-top: 2px;"><?= e($h['company_name']) ?></div>
                  <?php endif; ?>
                </td>
                <td><span dir="ltr"><?= e($h['mobile']) ?></span></td>
                <td><span class="stage-pill stage-<?= $h['stage'] ?>"><?= e(formatRenewalStageLabel((int)$h['stage'])) ?></span></td>
                <td>
                  <?php if ($h['status'] === 'sent'): ?>
                    <span class="badge badge-success"><i class="fas fa-check"></i> تم الإرسال</span>
                  <?php elseif ($h['status'] === 'failed'): ?>
                    <span class="badge badge-danger"><i class="fas fa-times"></i> فشل</span>
                    <?php if (!empty($h['response']) && strpos($h['response'], 'SESSION_NOT_CONNECTED') !== false): ?>
                      <div style="font-size: 10.5px; color: #b91c1c; margin-top: 3px;">جلسة الواتساب غير متصلة</div>
                    <?php endif; ?>
                  <?php else: ?>
                    <span class="badge badge-secondary">تم التخطي</span>
                  <?php endif; ?>
                </td>
                <td style="white-space: nowrap;">
                  <button type="button" class="btn btn-sm btn-outline" data-msg="<?= htmlspecialchars($h['message'], ENT_QUOTES, 'UTF-8') ?>" onclick="openHubMessageModal(this.getAttribute('data-msg'))">
                    <i class="fas fa-eye"></i> عرض الرسالة
                  </button>
                  <?php if ($h['status'] === 'failed'): ?>
                    <form method="POST" style="margin: 0; display: inline;" onsubmit="return confirm('إعادة هذا الإشعار إلى تبويب المراجعة مع تحديث عدد الأيام المتبقية لتاريخ اليوم؟')">
                      <?= csrfField() ?>
                      <input type="hidden" name="action" value="revert_to_pending">
                      <input type="hidden" name="return_tab" value="pending">
                      <input type="hidden" name="notification_id" value="<?= $h['id'] ?>">
                      <button type="submit" class="btn btn-sm btn-warning" style="background: #f59e0b; color: #fff; border-color: #f59e0b;">
                        <i class="fas fa-undo"></i> إعادة للمراجعة
                      </button>
                    </form>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
<?php endif; ?>

<!-- نافذة عرض الرسالة المنبثقة بتصميم واتساب احترافي (WhatsApp Preview Modal) -->
<div id="hubMessageModal" class="hub-modal" onclick="closeHubMessageModal(event)">
  <div class="hub-modal-content" onclick="event.stopPropagation()">
    
    <!-- رأس المودال الأخضر الاحترافي -->
    <div style="background: #008069; color: #ffffff; padding: 14px 20px; display: flex; justify-content: space-between; align-items: center;">
      <div style="display: flex; align-items: center; gap: 10px;">
        <i class="fab fa-whatsapp" style="font-size: 26px; color: #ffffff;"></i>
        <div>
          <h3 style="margin: 0; font-size: 15.5px; color: #ffffff; font-weight: 800;">معاينة رسالة التجديد للعميل</h3>
          <span style="font-size: 11.5px; color: rgba(255,255,255,0.85);">تنسيق مطابق لما يظهر على تطبيق الواتساب</span>
        </div>
      </div>
      
      <div style="display: flex; align-items: center; gap: 10px;">
        <button type="button" id="copyMsgBtn" onclick="copyMessageToClipboard()" style="background: rgba(255,255,255,0.18); color: #ffffff; border: 1px solid rgba(255,255,255,0.4); font-size: 12px; font-weight: 700; padding: 5px 12px; border-radius: 6px; cursor: pointer; display: inline-flex; align-items: center; gap: 5px; font-family: inherit;">
          <i class="far fa-copy"></i> نسخ النص
        </button>
        <button type="button" onclick="closeHubMessageModal()" style="background: transparent; border: none; color: #ffffff; font-size: 22px; cursor: pointer; padding: 0 4px; line-height: 1;" title="إغلاق">✕</button>
      </div>
    </div>

    <!-- صندوق محاكاة شات الواتساب -->
    <div style="background: #efeae2; padding: 18px 16px; max-height: 430px; overflow-y: auto; background-image: radial-gradient(#d6cfc3 1px, transparent 1px); background-size: 16px 16px;">
      <div style="max-width: 96%; margin: 0 auto;">
        <div id="hubMessageModalBubble" style="background: #ffffff; border-radius: 12px 0 12px 12px; padding: 16px 20px; box-shadow: 0 1px 3px rgba(0,0,0,0.12); font-size: 14px; line-height: 1.85; color: #111b21; font-family: 'Cairo', system-ui, sans-serif; white-space: pre-wrap; word-break: break-word;"></div>
      </div>
    </div>

    <!-- أسفل المودال -->
    <div style="background: #f8fafc; padding: 12px 20px; display: flex; justify-content: space-between; align-items: center; border-top: 1px solid var(--border-color);">
      <span style="font-size: 12px; color: var(--text-muted);"><i class="fas fa-check-double" style="color: #53bdeb; margin-left: 4px;"></i> الرسالة بصيغة نصية مباشرة جاهزة للعميل</span>
      <button type="button" class="btn btn-sm btn-secondary" onclick="closeHubMessageModal()">إغلاق</button>
    </div>
  </div>
</div>

<script>
let currentMessageRaw = '';

function formatWhatsappText(text) {
  if (!text) return '';
  let res = text
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;');

  // Blocks / Backtick quotes: Arabic-safe connected callout box (no isolated monospace glyphs)
  res = res.replace(/```([^`]+)```/g, '<div style="background:#f0fdf4; border-right:4px solid #10b981; padding:8px 12px; border-radius:6px; margin:8px 0; color:#166534; font-size:13px; font-weight:600; line-height:1.7;">$1</div>');
  res = res.replace(/`([^`\n]+)`/g, '<div style="background:#f0fdf4; border-right:4px solid #10b981; padding:8px 12px; border-radius:6px; margin:8px 0; color:#166534; font-size:13px; font-weight:600; line-height:1.7;">$1</div>');

  // Bold
  res = res.replace(/\*([^\*\n]+)\*/g, '<strong style="color: #0f172a; font-weight: 800;">$1</strong>');
  // Italic
  res = res.replace(/_([^_\n]+)_/g, '<em style="color: #334155;">$1</em>');
  // Strike
  res = res.replace(/~([^~\n]+)~/g, '<del style="color: #94a3b8;">$1</del>');
  // URLs
  res = res.replace(/(https?:\/\/[^\s<]+)/g, '<a href="$1" target="_blank" style="color: #0284c7; font-weight: 600; text-decoration: underline;">$1</a>');

  return res;
}

function openHubMessageModal(msgText) {
  currentMessageRaw = msgText || '';
  const modal = document.getElementById('hubMessageModal');
  const bubble = document.getElementById('hubMessageModalBubble');
  if (modal && bubble) {
    bubble.innerHTML = formatWhatsappText(currentMessageRaw);
    modal.classList.add('open');
  }
}

function closeHubMessageModal(e) {
  const modal = document.getElementById('hubMessageModal');
  if (modal) modal.classList.remove('open');
}

function copyMessageToClipboard() {
  if (!currentMessageRaw) return;
  navigator.clipboard.writeText(currentMessageRaw).then(() => {
    const btn = document.getElementById('copyMsgBtn');
    if (btn) {
      const orig = btn.innerHTML;
      btn.innerHTML = '<i class="fas fa-check"></i> تم النسخ!';
      btn.style.background = '#10b981';
      btn.style.borderColor = '#10b981';
      setTimeout(() => {
        btn.innerHTML = orig;
        btn.style.background = 'rgba(255,255,255,0.18)';
        btn.style.borderColor = 'rgba(255,255,255,0.4)';
      }, 2000);
    }
  });
}

// التحكم في التحديد الجماعي
function toggleSelectAllReviews(source) {
  const checkboxes = document.querySelectorAll('.review-item-checkbox');
  checkboxes.forEach(cb => cb.checked = source.checked);
  updateReviewSelectionCount();
}

function updateReviewSelectionCount() {
  const checked = document.querySelectorAll('.review-item-checkbox:checked').length;
  const countEl = document.getElementById('selectedReviewsCount');
  const btnApprove = document.getElementById('bulkApproveBtn');
  const btnSend = document.getElementById('bulkSendBtn');
  if (countEl) countEl.textContent = checked;
  if (btnApprove) btnApprove.disabled = (checked === 0);
  if (btnSend) btnSend.disabled = (checked === 0);
}

// إجراءات الكارت الفردية مع الحفاظ على المرحلة والفلاتر الحالية
const CURRENT_HUB_STAGE = <?= json_encode($_GET['stage'] ?? ($activeTab === 'pending' ? '30' : '')) ?>;
const CURRENT_HUB_STATUS_FILTER = <?= json_encode($_GET['status_filter'] ?? ($activeTab === 'pending' ? 'pending' : '')) ?>;

function appendHubReturnFilters(form) {
  if (CURRENT_HUB_STAGE !== '') {
    const sInput = document.createElement('input');
    sInput.type = 'hidden';
    sInput.name = 'return_stage';
    sInput.value = CURRENT_HUB_STAGE;
    form.appendChild(sInput);
  }
  if (CURRENT_HUB_STATUS_FILTER !== '') {
    const fInput = document.createElement('input');
    fInput.type = 'hidden';
    fInput.name = 'return_status_filter';
    fInput.value = CURRENT_HUB_STATUS_FILTER;
    form.appendChild(fInput);
  }
}

function sendSingleFromCard(notifId, btn) {
  if (!confirm('هل أنت متأكد من إرسال رسالة التجديد لهذا العميل الآن مباشرة عبر الواتساب؟')) return;
  const form = document.createElement('form');
  form.method = 'POST';
  form.action = 'renewals_hub.php?tab=pending';

  const csrf = document.querySelector('input[name="csrf_token"]');
  if (csrf) form.appendChild(csrf.cloneNode(true));

  const actionInput = document.createElement('input');
  actionInput.type = 'hidden';
  actionInput.name = 'action';
  actionInput.value = 'send_single';
  form.appendChild(actionInput);

  const idInput = document.createElement('input');
  idInput.type = 'hidden';
  idInput.name = 'notification_id';
  idInput.value = notifId;
  form.appendChild(idInput);

  appendHubReturnFilters(form);

  // إرسال النص المعدل إن وجد
  const textarea = document.querySelector(`textarea[name="message_${notifId}"]`);
  if (textarea) {
    const msgInput = document.createElement('input');
    msgInput.type = 'hidden';
    msgInput.name = 'message';
    msgInput.value = textarea.value;
    form.appendChild(msgInput);
  }

  document.body.appendChild(form);
  form.submit();
}

function approveSingleFromCard(notifId, btn) {
  const form = document.createElement('form');
  form.method = 'POST';
  form.action = 'renewals_hub.php?tab=pending';

  const csrf = document.querySelector('input[name="csrf_token"]');
  if (csrf) form.appendChild(csrf.cloneNode(true));

  const actionInput = document.createElement('input');
  actionInput.type = 'hidden';
  actionInput.name = 'action';
  actionInput.value = 'approve_single';
  form.appendChild(actionInput);

  const idInput = document.createElement('input');
  idInput.type = 'hidden';
  idInput.name = 'notification_id';
  idInput.value = notifId;
  form.appendChild(idInput);

  appendHubReturnFilters(form);

  const textarea = document.querySelector(`textarea[name="message_${notifId}"]`);
  if (textarea) {
    const msgInput = document.createElement('input');
    msgInput.type = 'hidden';
    msgInput.name = 'message';
    msgInput.value = textarea.value;
    form.appendChild(msgInput);
  }

  document.body.appendChild(form);
  form.submit();
}

function skipSingleFromCard(notifId) {
  if (!confirm('هل تريد تخطي هذا التنبيه لهذه المرحلة؟')) return;
  const form = document.createElement('form');
  form.method = 'POST';
  form.action = 'renewals_hub.php?tab=pending';

  const csrf = document.querySelector('input[name="csrf_token"]');
  if (csrf) form.appendChild(csrf.cloneNode(true));

  const actionInput = document.createElement('input');
  actionInput.type = 'hidden';
  actionInput.name = 'action';
  actionInput.value = 'skip_single';
  form.appendChild(actionInput);

  const idInput = document.createElement('input');
  idInput.type = 'hidden';
  idInput.name = 'notification_id';
  idInput.value = notifId;
  form.appendChild(idInput);

  appendHubReturnFilters(form);

  document.body.appendChild(form);
  form.submit();
}
</script>

<?php require_once INCLUDES_PATH . '/footer.php'; ?>

