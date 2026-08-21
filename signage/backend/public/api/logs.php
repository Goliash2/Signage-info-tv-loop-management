<?php
// backend/public/api/logs.php
// API endpoint to retrieve activity logs and login attempts

require_once __DIR__ . '/../../lib/app.php';
require_once __DIR__ . '/../../lib/logger.php';

requireAuth();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    jsonResponse(['error' => t('err.method')], 405);
}

global $pdo;

$type = $_GET['type'] ?? 'activity'; // 'activity' or 'login'
$limit = min((int)($_GET['limit'] ?? 100), 1000); // Max 1000 records
$offset = (int)($_GET['offset'] ?? 0);
$userId = $_GET['user_id'] ?? null;
$action = $_GET['action'] ?? null;

try {
    if ($type === 'activity') {
        // Build query for activity logs
        $sql = "SELECT 
                    al.*,
                    u.username
                FROM activity_logs al
                LEFT JOIN users u ON al.user_id = u.id
                WHERE 1=1";
        
        $params = [];
        
        if ($userId) {
            $sql .= " AND al.user_id = :user_id";
            $params[':user_id'] = $userId;
        }
        
        if ($action) {
            $sql .= " AND al.action = :action";
            $params[':action'] = $action;
        }
        
        $sql .= " ORDER BY al.created_at DESC LIMIT :limit OFFSET :offset";
        
        $stmt = $pdo->prepare($sql);
        
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        
        $stmt->execute();
        $logs = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        // Parse JSON details
        foreach ($logs as &$log) {
            if ($log['details']) {
                $log['details'] = json_decode($log['details'], true);
            }
        }
        
        // Get total count
        $countSql = "SELECT COUNT(*) FROM activity_logs WHERE 1=1";
        if ($userId) {
            $countSql .= " AND user_id = :user_id";
        }
        if ($action) {
            $countSql .= " AND action = :action";
        }
        
        $countStmt = $pdo->prepare($countSql);
        foreach ($params as $key => $value) {
            $countStmt->bindValue($key, $value);
        }
        $countStmt->execute();
        $total = $countStmt->fetchColumn();
        
        jsonResponse([
            'logs' => $logs,
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset
        ]);
        
    } else if ($type === 'login') {
        // Build query for login attempts
        $sql = "SELECT * FROM login_attempts WHERE 1=1";
        
        $params = [];
        
        $username = $_GET['username'] ?? null;
        $ipAddress = $_GET['ip'] ?? null;
        $successOnly = $_GET['success_only'] ?? null;
        
        if ($username) {
            $sql .= " AND username = :username";
            $params[':username'] = $username;
        }
        
        if ($ipAddress) {
            $sql .= " AND ip_address = :ip_address";
            $params[':ip_address'] = $ipAddress;
        }
        
        if ($successOnly !== null) {
            $sql .= " AND success = :success";
            $params[':success'] = $successOnly ? 1 : 0;
        }
        
        $sql .= " ORDER BY attempted_at DESC LIMIT :limit OFFSET :offset";
        
        $stmt = $pdo->prepare($sql);
        
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        
        $stmt->execute();
        $logs = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        // Get total count
        $countSql = "SELECT COUNT(*) FROM login_attempts WHERE 1=1";
        if ($username) {
            $countSql .= " AND username = :username";
        }
        if ($ipAddress) {
            $countSql .= " AND ip_address = :ip_address";
        }
        if ($successOnly !== null) {
            $countSql .= " AND success = :success";
        }
        
        $countStmt = $pdo->prepare($countSql);
        foreach ($params as $key => $value) {
            $countStmt->bindValue($key, $value);
        }
        $countStmt->execute();
        $total = $countStmt->fetchColumn();
        
        jsonResponse([
            'logs' => $logs,
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset
        ]);
        
    } else {
        jsonResponse(['error' => t('err.log_type')], 400);
    }
    
} catch (PDOException $e) {
    jsonResponse(['error' => t('err.db_error')], 500);
}
