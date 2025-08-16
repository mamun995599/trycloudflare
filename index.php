<?php
date_default_timezone_set('Asia/Dhaka');

// Configuration
define('CONFIG_FILE', 'conf.xml');
define('LOG_FILE', 'tunnel.log');
define('PID_FILE', 'tunnel.pid');
define('MAIN_LOG_FILE', 'logs.txt');

// Include PHPMailer
require 'PHPMailer/src/PHPMailer.php';
require 'PHPMailer/src/SMTP.php';
require 'PHPMailer/src/Exception.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

// Function to read XML configuration
function read_config() {
    if (!file_exists(CONFIG_FILE)) {
        // Create default config if it doesn't exist
        $default_config = new SimpleXMLElement('<config/>');
        $default_config->addChild('tunnel_url', 'http://localhost:8080');
        $default_config->addChild('sender_email', '');
        $default_config->addChild('app_password', '');
        $default_config->addChild('receiver_emails', '');
        $default_config->addChild('last_tunnel_url', '');
        $default_config->asXML(CONFIG_FILE);
    }
    
    $config = simplexml_load_file(CONFIG_FILE);
    return [
        'tunnel_url' => (string)$config->tunnel_url,
        'sender_email' => (string)$config->sender_email,
        'app_password' => (string)$config->app_password,
        'receiver_emails' => (string)$config->receiver_emails,
        'last_tunnel_url' => (string)$config->last_tunnel_url
    ];
}

// Function to save XML configuration
function save_config($config) {
    $xml = new SimpleXMLElement('<config/>');
    $xml->addChild('tunnel_url', $config['tunnel_url']);
    $xml->addChild('sender_email', $config['sender_email']);
    $xml->addChild('app_password', $config['app_password']);
    $xml->addChild('receiver_emails', $config['receiver_emails']);
    $xml->addChild('last_tunnel_url', $config['last_tunnel_url']);
    $xml->asXML(CONFIG_FILE);
}

// Function to send email notification
function send_email($tunnel_url, $sender_email, $app_password, $receiver_emails) {
    $mail = new PHPMailer(true);
    
    try {
        // SMTP configuration
        $mail->isSMTP();
        $mail->Host       = 'smtp.gmail.com';
        $mail->SMTPAuth   = true;
        $mail->Username   = $sender_email;
        $mail->Password   = $app_password;
        $mail->SMTPSecure = 'ssl';
        $mail->Port       = 465;
        
        // Extract subdomain from URL
        preg_match('/https:\/\/([a-zA-Z0-9-]+)\.trycloudflare\.com/', $tunnel_url, $matches);
        $subdomain = $matches[1] ?? 'unknown';
        
        // Recipients
        $mail->setFrom($sender_email, 'Cloudflared');
        $receiver_emails_array = array_filter(array_map('trim', explode(',', $receiver_emails)));
        foreach ($receiver_emails_array as $email) {
            $mail->addAddress($email);
        }
        
        // Content
        $mail->isHTML(false);
        $mail->Subject = "$subdomain || PC Cloudflared Tunnel URL";
        $mail->Body    = "Hi,\n\nA new Cloudflared tunnel URL has been detected:\n\n$tunnel_url\n\nRegards,\nCloudflared";
        
        $mail->send();
        
        // Log the email sending
        $logEntry = "[" . date('Y-m-d H:i:s') . "] Email notification sent for URL: $tunnel_url\n";
        file_put_contents(MAIN_LOG_FILE, $logEntry, FILE_APPEND);
        
        return true;
    } catch (Exception $e) {
        // Log the error
        $logEntry = "[" . date('Y-m-d H:i:s') . "] Email sending failed: " . $mail->ErrorInfo . "\n";
        file_put_contents(MAIN_LOG_FILE, $logEntry, FILE_APPEND);
        
        return false;
    }
}

// Function to get cloudflared process IDs
function get_cloudflared_pids() {
    // Get all cloudflared.exe processes
    exec('tasklist /FI "IMAGENAME eq cloudflared.exe" /FO CSV', $output, $retval);
    
    $pids = [];
    if ($retval === 0) {
        // Skip header line
        for ($i = 1; $i < count($output); $i++) {
            $line = str_getcsv($output[$i]);
            if (isset($line[1])) {
                $pids[] = (int)$line[1];
            }
        }
    }
    
    return $pids;
}

// Function to check if the process is running
function is_process_running() {
    return !empty(get_cloudflared_pids());
}

// Function to start the tunnel process
function start_tunnel_process($port) {
    global $config;
    
    // Clean up old log file if it exists
    if (file_exists(LOG_FILE)) {
        unlink(LOG_FILE);
    }
    
    // Update the tunnel URL in config
    $config["tunnel_url"] = "http://localhost:$port";
    save_config($config);
    
    // Start the process in the background (Windows compatible)
    $cmd = "cloudflared.exe tunnel --url http://localhost:$port >> " . LOG_FILE . " 2>&1";
    pclose(popen("start /B " . $cmd, "r"));
    
    // Create PID file with timestamp (we'll use this to track when we started it)
    file_put_contents(PID_FILE, time());
    
    // Log the action
    $logEntry = "[" . date('Y-m-d H:i:s') . "] Tunnel process started for port: $port\n";
    file_put_contents(MAIN_LOG_FILE, $logEntry, FILE_APPEND);
    
    return true;
}

// Function to stop the tunnel process
function stop_tunnel_process() {
    // Get all cloudflared.exe processes
    $pids = get_cloudflared_pids();
    
    $stopped = false;
    foreach ($pids as $pid) {
        // Terminate the process (Windows compatible)
        exec("taskkill /F /PID $pid", $output, $retval);
        if ($retval === 0) {
            $stopped = true;
        }
    }
    
    // Remove the PID file
    if (file_exists(PID_FILE)) {
        unlink(PID_FILE);
    }
    
    // Log the action
    $logEntry = "[" . date('Y-m-d H:i:s') . "] Tunnel process stopped\n";
    file_put_contents(MAIN_LOG_FILE, $logEntry, FILE_APPEND);
    
    return $stopped;
}

// Function to get the current tunnel URL
function get_tunnel_url() {
    if (file_exists(LOG_FILE)) {
        $log_content = file_get_contents(LOG_FILE);
        if (preg_match('/https:\/\/([a-zA-Z0-9-]+)\.trycloudflare\.com/', $log_content, $matches)) {
            return $matches[0];
        }
    }
    return null;
}

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Load current config
    $config = read_config();
    
    // Handle toggle request
    if (isset($_POST['toggle_tunnel'])) {
        $action = $_POST['toggle_tunnel'];
        
        if ($action === 'start') {
            $port = isset($_POST['port']) ? (int)$_POST['port'] : 8080;
            start_tunnel_process($port);
        } elseif ($action === 'stop') {
            stop_tunnel_process();
        }
        
        // Redirect to avoid form resubmission
        header("Location: " . $_SERVER['PHP_SELF']);
        exit;
    }
    
    // Handle port change
    if (isset($_POST['update_port'])) {
        $config['tunnel_url'] = "http://localhost:" . (int)$_POST['port'];
        save_config($config);
        
        // Redirect to avoid form resubmission
        header("Location: " . $_SERVER['PHP_SELF']);
        exit;
    }
    
    // Handle config update
    if (isset($_POST['update_config'])) {
        $config['sender_email'] = $_POST['sender_email'];
        $config['app_password'] = $_POST['app_password'];
        $config['receiver_emails'] = $_POST['receiver_emails'];
        save_config($config);
        
        // Redirect to avoid form resubmission
        header("Location: " . $_SERVER['PHP_SELF']);
        exit;
    }
    
    // Handle test email
    if (isset($_POST['test_email'])) {
        $tunnel_url = get_tunnel_url();
        if ($tunnel_url && !empty($config['sender_email']) && !empty($config['app_password']) && !empty($config['receiver_emails'])) {
            if (send_email($tunnel_url, $config['sender_email'], $config['app_password'], $config['receiver_emails'])) {
                $email_status = "Test email sent successfully!";
            } else {
                $email_status = "Failed to send test email. Check logs for details.";
            }
        } else {
            $email_status = "Cannot send test email. Please ensure tunnel is running and email settings are configured.";
        }
    }
}

// Load configuration
$config = read_config();
$tunnelLocalUrl = $config["tunnel_url"] ?? "http://localhost:8080";
$senderEmail = $config["sender_email"] ?? "";
$appPassword = $config["app_password"] ?? "";
$receiverEmails = $config["receiver_emails"] ?? "";
$lastTunnelUrl = $config["last_tunnel_url"] ?? "";

// Extract port from tunnel URL
$port = 8080;
if (preg_match('/http:\/\/localhost:(\d+)/', $tunnelLocalUrl, $matches)) {
    $port = (int)$matches[1];
}

// Check if the process is currently running
$isRunning = is_process_running();

// Get the current tunnel URL
$tunnelUrl = get_tunnel_url();

// Check for new tunnel URL and send email notification
if ($isRunning && $tunnelUrl && $tunnelUrl !== $lastTunnelUrl) {
    if (!empty($senderEmail) && !empty($appPassword) && !empty($receiverEmails)) {
        send_email($tunnelUrl, $senderEmail, $appPassword, $receiverEmails);
    }
    
    // Update the last tunnel URL in config
    $config['last_tunnel_url'] = $tunnelUrl;
    save_config($config);
}

// Get the last 50 log entries
$logEntries = [];
if (file_exists(MAIN_LOG_FILE)) {
    $logs = file(MAIN_LOG_FILE, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    $logEntries = array_slice($logs, -50); // Get last 50 entries
    $logEntries = array_reverse($logEntries); // Show newest first
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cloudflare Tunnel Monitor</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
    <style>
        body {
            background-color: #f8f9fa;
            padding: 20px;
        }
        .card {
            margin-bottom: 20px;
            box-shadow: 0 4px 6px rgba(0, 0, 0, 0.1);
        }
        .card-header {
            font-weight: bold;
        }
        .log-entry {
            padding: 8px;
            margin-bottom: 5px;
            border-radius: 4px;
            font-family: monospace;
        }
        .log-success {
            background-color: #d4edda;
            color: #155724;
        }
        .log-error {
            background-color: #f8d7da;
            color: #721c24;
        }
        .log-info {
            background-color: #d1ecf1;
            color: #0c5460;
        }
        .log-warning {
            background-color: #fff3cd;
            color: #856404;
        }
        .status-running {
            color: #28a745;
        }
        .status-stopped {
            color: #dc3545;
        }
        .status-indicator {
            display: inline-block;
            width: 12px;
            height: 12px;
            border-radius: 50%;
            margin-right: 8px;
        }
        .status-indicator.running {
            background-color: #28a745;
            animation: pulse 2s infinite;
        }
        .status-indicator.stopped {
            background-color: #dc3545;
        }
        @keyframes pulse {
            0% {
                box-shadow: 0 0 0 0 rgba(40, 167, 69, 0.4);
            }
            70% {
                box-shadow: 0 0 0 10px rgba(40, 167, 69, 0);
            }
            100% {
                box-shadow: 0 0 0 0 rgba(40, 167, 69, 0);
            }
        }
        .control-panel {
            background-color: #e9ecef;
            padding: 15px;
            border-radius: 5px;
            margin-bottom: 20px;
        }
        .btn-start {
            background-color: #28a745;
            border-color: #28a745;
        }
        .btn-start:hover {
            background-color: #218838;
            border-color: #1e7e34;
        }
        .btn-stop {
            background-color: #dc3545;
            border-color: #dc3545;
        }
        .btn-stop:hover {
            background-color: #c82333;
            border-color: #bd2130;
        }
        .tunnel-url {
            background-color: #f8f9fa;
            padding: 10px;
            border-radius: 5px;
            font-family: monospace;
            word-break: break-all;
        }
        .refresh-btn {
            position: fixed;
            bottom: 20px;
            right: 20px;
            width: 60px;
            height: 60px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            box-shadow: 0 4px 8px rgba(0,0,0,0.2);
        }
        .tunnel-info {
            background-color: #e7f3ff;
            border-left: 4px solid #2196F3;
            padding: 10px;
            margin-bottom: 20px;
            border-radius: 4px;
        }
        .email-status {
            padding: 10px;
            border-radius: 5px;
            margin-bottom: 15px;
        }
        .email-status.success {
            background-color: #d4edda;
            color: #155724;
            border: 1px solid #c3e6cb;
        }
        .email-status.error {
            background-color: #f8d7da;
            color: #721c24;
            border: 1px solid #f5c6cb;
        }
        .qr-code-container {
            text-align: center;
            margin-top: 15px;
        }
        .qr-code {
            border: 1px solid #ddd;
            padding: 10px;
            border-radius: 5px;
            display: inline-block;
            background-color: white;
            margin-bottom: 10px;
        }
    </style>
</head>
<body>
    <div class="container">
        <h1 class="mb-4 text-center">
            <i class="bi bi-cloud-arrow-up"></i> Cloudflare Tunnel Monitor
        </h1>
        
        <div class="tunnel-info">
            <h5><i class="bi bi-info-circle"></i> Cloudflare Tunnel</h5>
            <p>This tool creates a secure tunnel to your local server using Cloudflare. Make sure cloudflared.exe is installed and accessible.</p>
        </div>
        
        <!-- Email Status Notification -->
        <?php if (isset($email_status)): ?>
            <div class="email-status <?= strpos($email_status, 'successfully') !== false ? 'success' : 'error' ?>">
                <?= $email_status ?>
            </div>
        <?php endif; ?>
        
        <!-- Control Panel -->
        <div class="control-panel">
            <div class="d-flex justify-content-between align-items-center">
                <div>
                    <h5 class="mb-0">Tunnel Control</h5>
                    <p class="mb-0">Start or stop the Cloudflare tunnel</p>
                </div>
                <div class="d-flex align-items-center">
                    <form method="post" class="d-flex align-items-center">
                        <?php if (!$isRunning): ?>
                            <div class="me-2">
                                <input type="number" class="form-control" name="port" value="<?= $port ?>" min="1" max="65535" style="width: 100px;">
                            </div>
                        <?php endif; ?>
                        <button type="submit" name="toggle_tunnel" value="<?= $isRunning ? 'stop' : 'start' ?>" class="btn <?= $isRunning ? 'btn-stop' : 'btn-start' ?>">
                            <i class="bi bi-<?= $isRunning ? 'stop' : 'play' ?>-circle"></i> 
                            <?= $isRunning ? 'Stop' : 'Start' ?> Tunnel
                        </button>
                    </form>
                </div>
            </div>
        </div>
        
        <div class="row">
            <div class="col-md-6">
                <div class="card">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <span>Tunnel Status</span>
                        <span id="processStatus">
                            <span class="status-indicator <?= $isRunning ? 'running' : 'stopped' ?>"></span>
                            <span class="<?= $isRunning ? 'status-running' : 'status-stopped' ?>">
                                <?= $isRunning ? 'Running' : 'Stopped' ?>
                            </span>
                        </span>
                    </div>
                    <div class="card-body">
                        <?php if ($isRunning && $tunnelUrl): ?>
                            <div class="mb-3">
                                <h5>Tunnel URL</h5>
                                <div class="tunnel-url"><?= $tunnelUrl ?></div>
                                <div class="mt-2">
                                    <button class="btn btn-sm btn-outline-primary" onclick="copyToClipboard('<?= $tunnelUrl ?>')">
                                        <i class="bi bi-clipboard"></i> Copy URL
                                    </button>
                                    <a href="<?= $tunnelUrl ?>" target="_blank" class="btn btn-sm btn-outline-success">
                                        <i class="bi bi-box-arrow-up-right"></i> Open URL
                                    </a>
                                </div>
                                
                                <!-- QR Code -->
                                <div class="qr-code-container">
                                    <h6>QR Code</h6>
                                    <div id="qrcode" class="qr-code"></div>
                                    <button class="btn btn-sm btn-outline-secondary" onclick="downloadQR()">
                                        <i class="bi bi-download"></i> Download QR
                                    </button>
                                </div>
                            </div>
                        <?php endif; ?>
                        
                        <div class="mb-3">
                            <h5>Current Configuration</h5>
                            <ul class="list-group">
                                <li class="list-group-item">Local Port: <code><?= $port ?></code></li>
                                <li class="list-group-item">Local URL: <code><?= $tunnelLocalUrl ?></code></li>
                                <li class="list-group-item">Sender Email: <code><?= $senderEmail ?: 'Not configured' ?></code></li>
                                <li class="list-group-item">Receiver Emails: <code><?= $receiverEmails ?: 'Not configured' ?></code></li>
                                <li class="list-group-item">Last Tunnel URL: <code><?= $lastTunnelUrl ?: 'None' ?></code></li>
                            </ul>
                        </div>
                    </div>
                </div>
            </div>
            
            <div class="col-md-6">
                <div class="card">
                    <div class="card-header">
                        <i class="bi bi-gear"></i> Configuration
                    </div>
                    <div class="card-body">
                        <form method="post">
                            <div class="mb-3">
                                <label for="port" class="form-label">Local Port</label>
                                <input type="number" class="form-control" id="port" name="port" value="<?= $port ?>" min="1" max="65535" required>
                                <small class="form-text text-muted">The local port that Cloudflare will tunnel to.</small>
                            </div>
                            
                            <div class="mb-3">
                                <label for="sender_email" class="form-label">Sender Email</label>
                                <input type="email" class="form-control" id="sender_email" name="sender_email" value="<?= htmlspecialchars($senderEmail) ?>">
                                <small class="form-text text-muted">Gmail address to send notifications from.</small>
                            </div>
                            
                            <div class="mb-3">
                                <label for="app_password" class="form-label">App Password</label>
                                <input type="password" class="form-control" id="app_password" name="app_password" value="<?= htmlspecialchars($appPassword) ?>">
                                <small class="form-text text-muted">Gmail app password for authentication.</small>
                            </div>
                            
                            <div class="mb-3">
                                <label for="receiver_emails" class="form-label">Receiver Emails</label>
                                <input type="text" class="form-control" id="receiver_emails" name="receiver_emails" value="<?= htmlspecialchars($receiverEmails) ?>">
                                <small class="form-text text-muted">Comma-separated list of email addresses to notify.</small>
                            </div>
                            
                            <div class="d-flex justify-content-between">
                                <button type="submit" name="update_config" class="btn btn-primary">
                                    <i class="bi bi-save"></i> Save Configuration
                                </button>
                                <button type="submit" name="test_email" class="btn btn-outline-info">
                                    <i class="bi bi-envelope"></i> Test Email
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>
        
        <div class="card">
            <div class="card-header">
                <i class="bi bi-journal-text"></i> Activity Logs
            </div>
            <div class="card-body">
                <?php if (empty($logEntries)): ?>
                    <div class="text-center text-muted">No log entries found</div>
                <?php else: ?>
                    <?php foreach ($logEntries as $entry): ?>
                        <?php
                        // Determine log entry type
                        $class = 'log-info';
                        if (strpos($entry, 'started') !== false) {
                            $class = 'log-success';
                        } elseif (strpos($entry, 'stopped') !== false) {
                            $class = 'log-warning';
                        } elseif (strpos($entry, 'ERROR') !== false || strpos($entry, 'Failed') !== false) {
                            $class = 'log-error';
                        } elseif (strpos($entry, 'Email notification sent') !== false) {
                            $class = 'log-success';
                        }
                        ?>
                        <div class="<?= $class ?>">
                            <?= htmlspecialchars($entry) ?>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
    
    <button class="btn btn-primary refresh-btn" onclick="location.reload()">
        <i class="bi bi-arrow-clockwise"></i>
    </button>
    
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        // Generate QR code if tunnel URL is available
        <?php if ($isRunning && $tunnelUrl): ?>
            document.addEventListener('DOMContentLoaded', function() {
                new QRCode(document.getElementById("qrcode"), {
                    text: "<?= $tunnelUrl ?>",
                    width: 128,
                    height: 128
                });
            });
        <?php endif; ?>
        
        function copyToClipboard(text) {
            navigator.clipboard.writeText(text).then(function() {
                alert('URL copied to clipboard!');
            }, function(err) {
                console.error('Could not copy text: ', err);
                alert('Failed to copy URL to clipboard.');
            });
        }
        
        function downloadQR() {
            <?php if ($tunnelUrl): ?>
                // Get the canvas element
                const canvas = document.querySelector('#qrcode canvas');
                
                if (canvas) {
                    // Create a download link
                    const link = document.createElement('a');
                    link.download = 'tunnel-qr.png';
                    link.href = canvas.toDataURL('image/png');
                    
                    // Trigger the download
                    document.body.appendChild(link);
                    link.click();
                    document.body.removeChild(link);
                }
            <?php endif; ?>
        }
        
        // Auto-refresh every 30 seconds
        setInterval(function() {
            location.reload();
        }, 30000);
    </script>
</body>
</html>