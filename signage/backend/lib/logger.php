<?php
// backend/lib/logger.php
// Logging utilities for activity tracking

require_once __DIR__ . '/../conf/conf.php';

/**
 * Log a user activity
 * 
 * @param string $action Action performed (e.g., 'upload', 'edit', 'delete')
 * @param string|null $entityType Type of entity affected (e.g., 'item', 'user')
 * @param int|null $entityId ID of the affected entity
 * @param array|null $details Additional details to store as JSON
 * @param int|null $userId User ID (defaults to current session user)
 */
function logActivity($action, $entityType = null, $entityId = null, $details = null, $userId = null) {
    global $pdo;
    
    // Get user ID from session if not provided
    if ($userId === null) {
        $userId = $_SESSION['user_id'] ?? null;
    }
    
    // Get client information
    $ipAddress = getClientIP();
    $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? null;
    
    // Convert details to JSON if it's an array
    $detailsJson = $details ? json_encode($details) : null;
    
    try {
        $stmt = $pdo->prepare("
            INSERT INTO activity_logs 
            (user_id, action, entity_type, entity_id, details, ip_address, user_agent, created_at)
            VALUES 
            (:user_id, :action, :entity_type, :entity_id, :details, :ip_address, :user_agent, :created_at)
        ");
        
        $stmt->execute([
            ':user_id' => $userId,
            ':action' => $action,
            ':entity_type' => $entityType,
            ':entity_id' => $entityId,
            ':details' => $detailsJson,
            ':ip_address' => $ipAddress,
            ':user_agent' => $userAgent,
            ':created_at' => date('Y-m-d H:i:s')
        ]);
        
        return true;
    } catch (PDOException $e) {
        error_log("Failed to log activity: " . $e->getMessage());
        return false;
    }
}

/**
 * Log a login attempt
 * 
 * @param string $username Username attempted
 * @param bool $success Whether login was successful
 * @param string|null $failureReason Reason for failure if unsuccessful
 * @return bool Success status
 */
function logLoginAttempt($username, $success, $failureReason = null) {
    global $pdo;
    
    $ipAddress = getClientIP();
    $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? null;
    
    try {
        $stmt = $pdo->prepare("
            INSERT INTO login_attempts 
            (username, ip_address, user_agent, success, failure_reason, attempted_at)
            VALUES 
            (:username, :ip_address, :user_agent, :success, :failure_reason, :attempted_at)
        ");
        
        $stmt->execute([
            ':username' => $username,
            ':ip_address' => $ipAddress,
            ':user_agent' => $userAgent,
            ':success' => $success ? 1 : 0,
            ':failure_reason' => $failureReason,
            ':attempted_at' => date('Y-m-d H:i:s')
        ]);
        
        return true;
    } catch (PDOException $e) {
        error_log("Failed to log login attempt: " . $e->getMessage());
        return false;
    }
}

/**
 * Check if an IP address is rate limited
 * 
 * @param string $ipAddress IP address to check
 * @param int $maxAttempts Maximum failed attempts allowed (default: 5)
 * @param int $timeWindowMinutes Time window in minutes (default: 5)
 * @return bool True if rate limited, false otherwise
 */
function isRateLimited($ipAddress, $maxAttempts = 5, $timeWindowMinutes = 5) {
    global $pdo;
    
    $cutoffTime = date('Y-m-d H:i:s', strtotime("-{$timeWindowMinutes} minutes"));
    
    try {
        $stmt = $pdo->prepare("
            SELECT COUNT(*) as failed_count
            FROM login_attempts
            WHERE ip_address = :ip_address
            AND success = 0
            AND attempted_at > :cutoff_time
        ");
        
        $stmt->execute([
            ':ip_address' => $ipAddress,
            ':cutoff_time' => $cutoffTime
        ]);
        
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        $failedCount = $result['failed_count'] ?? 0;
        
        return $failedCount >= $maxAttempts;
    } catch (PDOException $e) {
        error_log("Failed to check rate limit: " . $e->getMessage());
        return false; // Fail open to avoid locking out legitimate users
    }
}

/**
 * Get the number of failed login attempts for an IP
 * 
 * @param string $ipAddress IP address to check
 * @param int $timeWindowMinutes Time window in minutes (default: 5)
 * @return array Array with 'count' and 'time_remaining' in seconds
 */
function getFailedAttempts($ipAddress, $timeWindowMinutes = 5) {
    global $pdo;
    
    $cutoffTime = date('Y-m-d H:i:s', strtotime("-{$timeWindowMinutes} minutes"));
    
    try {
        $stmt = $pdo->prepare("
            SELECT COUNT(*) as failed_count, MAX(attempted_at) as last_attempt
            FROM login_attempts
            WHERE ip_address = :ip_address
            AND success = 0
            AND attempted_at > :cutoff_time
        ");
        
        $stmt->execute([
            ':ip_address' => $ipAddress,
            ':cutoff_time' => $cutoffTime
        ]);
        
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        $failedCount = $result['failed_count'] ?? 0;
        $lastAttempt = $result['last_attempt'] ?? null;
        
        $timeRemaining = 0;
        if ($lastAttempt) {
            $unlockTime = strtotime($lastAttempt) + ($timeWindowMinutes * 60);
            $timeRemaining = max(0, $unlockTime - time());
        }
        
        return [
            'count' => $failedCount,
            'time_remaining' => $timeRemaining
        ];
    } catch (PDOException $e) {
        error_log("Failed to get failed attempts: " . $e->getMessage());
        return ['count' => 0, 'time_remaining' => 0];
    }
}

/**
 * Get client IP address (handles proxies and load balancers)
 * 
 * @return string Client IP address
 */
function getClientIP() {
    $remoteAddr = $_SERVER['REMOTE_ADDR'] ?? '';

    // Forwarding headers are trivially spoofable, so they are only honoured
    // when the request actually arrived from a proxy we configured. Without
    // this check anyone could defeat the login rate limiter simply by sending
    // a different X-Forwarded-For on every attempt.
    $trustedProxies = getAppConfig()['trusted_proxies'];

    if ($trustedProxies && in_array($remoteAddr, $trustedProxies, true)) {
        $forwardedKeys = [
            'HTTP_CF_CONNECTING_IP',  // Cloudflare
            'HTTP_X_FORWARDED_FOR',   // Proxy/Load Balancer
            'HTTP_X_REAL_IP',         // Nginx proxy
        ];

        foreach ($forwardedKeys as $key) {
            if (empty($_SERVER[$key])) {
                continue;
            }

            $ip = $_SERVER[$key];
            // X-Forwarded-For can carry a chain; the left-most entry is the
            // original client.
            if (strpos($ip, ',') !== false) {
                $ip = trim(explode(',', $ip)[0]);
            }

            if (filter_var($ip, FILTER_VALIDATE_IP)) {
                return $ip;
            }
        }
    }

    if (filter_var($remoteAddr, FILTER_VALIDATE_IP)) {
        return $remoteAddr;
    }

    return 'unknown';
}

/**
 * Clean up old log entries
 * 
 * @param int $daysToKeep Number of days to keep logs (default: 90)
 * @return array Number of deleted records from each table
 */
function cleanupOldLogs($daysToKeep = 90) {
    global $pdo;
    
    $cutoffDate = date('Y-m-d H:i:s', strtotime("-{$daysToKeep} days"));
    
    try {
        // Clean activity logs
        $stmt = $pdo->prepare("DELETE FROM activity_logs WHERE created_at < :cutoff_date");
        $stmt->execute([':cutoff_date' => $cutoffDate]);
        $activityDeleted = $stmt->rowCount();
        
        // Clean login attempts
        $stmt = $pdo->prepare("DELETE FROM login_attempts WHERE attempted_at < :cutoff_date");
        $stmt->execute([':cutoff_date' => $cutoffDate]);
        $attemptsDeleted = $stmt->rowCount();
        
        return [
            'activity_logs' => $activityDeleted,
            'login_attempts' => $attemptsDeleted
        ];
    } catch (PDOException $e) {
        error_log("Failed to cleanup old logs: " . $e->getMessage());
        return ['activity_logs' => 0, 'login_attempts' => 0];
    }
}
