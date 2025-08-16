<?php
date_default_timezone_set('Asia/Dhaka');

// Include PHPMailer
require 'PHPMailer/src/PHPMailer.php';
require 'PHPMailer/src/SMTP.php';
require 'PHPMailer/src/Exception.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

// Configuration
define('CONFIG_FILE', 'conf.txt');
define('TEMP_LOG_FILE', 'tunnel.log');
define('MAIN_LOG_FILE', 'logs.txt');

// Read configuration
function read_config($file_path) {
    if (!file_exists($file_path)) {
        die("Configuration file not found: " . $file_path . "\n");
    }
    
    $config = [];
    $lines = file($file_path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    
    foreach ($lines as $line) {
        if (strpos($line, "=") !== false) {
            list($key, $val) = explode("=", $line, 2);
            $config[trim($key)] = trim($val);
        }
    }
    
    return $config;
}

// Send email notification
function send_email($tunnel_url, $subdomain, $sender_email, $app_password, $receiver_emails) {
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
        
        // Recipients
        $mail->setFrom($sender_email, 'Cloudflared');
        foreach ($receiver_emails as $email) {
            $mail->addAddress($email);
        }
        
        // Content
        $mail->isHTML(false);
        $mail->Subject = "$subdomain || PC Cloudflared Tunnel URL";
        $mail->Body    = "Hi,\n\nA new Cloudflared tunnel URL has been detected:\n\n$tunnel_url\n\nRegards,\nCloudflared";
        
        $mail->send();
        echo "Email sent successfully.\n";
    } catch (Exception $e) {
        echo "Email sending failed: {$mail->ErrorInfo}\n";
    }
}

// Process new tunnel URL
function process_tunnel_url($tunnel_url, $subdomain, $sender_email, $app_password, $receiver_emails) {
    static $last_url = "";
    
    if ($tunnel_url !== $last_url) {
        $last_url = $tunnel_url;
        
        echo "NEW TUNNEL URL DETECTED: $tunnel_url\n";
        
        // Read existing logs
        $old_content = @file_get_contents(MAIN_LOG_FILE) ?: "";
        
        // Check if there was an old URL in the logs
        if (preg_match('/https:\/\/([a-zA-Z0-9-]+)\.trycloudflare\.com/', $old_content, $old_match)) {
            $old_subdomain = $old_match[1];
            $old_url_file = "$old_subdomain.url";
            
            // Remove old URL file if it exists
            if (file_exists($old_url_file)) {
                @unlink($old_url_file);
                echo "Removed old URL file: $old_url_file\n";
            }
        }
        
        // Create new log entry
        $timestamp = date("#m/d/Y h:i A");
        $entry = "$timestamp\n$tunnel_url\n\n";
        
        // Update logs
        file_put_contents(MAIN_LOG_FILE, $entry . $old_content);
        echo "Updated log file with new tunnel URL\n";
        
        // Create .url file
        file_put_contents("$subdomain.url", "[InternetShortcut]\nURL=$tunnel_url\n");
        echo "Created shortcut file: $subdomain.url\n";
        
        // Send email notification
        send_email($tunnel_url, $subdomain, $sender_email, $app_password, $receiver_emails);
        
        return true;
    }
    
    return false;
}

// Main script
echo "Starting Cloudflare Tunnel Monitor...\n";

// Read configuration
$config = read_config(CONFIG_FILE);

// Extract configuration values
$tunnel_local_url = $config["tunnel_url"] ?? "http://localhost:8080";
$sender_email     = $config["sender_email"] ?? "";
$app_password     = $config["app_password"] ?? "";
$receiver_emails  = array_filter(array_map('trim', explode(",", $config["receiver_emails"] ?? "")));

echo "Configuration loaded:\n";
echo "  Tunnel URL: $tunnel_local_url\n";
echo "  Sender Email: $sender_email\n";
echo "  Receiver Emails: " . implode(', ', $receiver_emails) . "\n";

// Clean up the temporary log file if it exists
if (file_exists(TEMP_LOG_FILE)) {
    unlink(TEMP_LOG_FILE);
    echo "Cleaned up existing temporary log file\n";
}

// Start cloudflared process in the background and redirect output to log file
$cmd = "cloudflared.exe tunnel --url " . escapeshellarg($tunnel_local_url) . " >> " . TEMP_LOG_FILE . " 2>&1";
// Use 'start /B' to run in background on Windows
pclose(popen("start /B " . $cmd, "r"));

echo "Cloudflared process started. Monitoring for tunnel URL...\n";

$pos = 0; // Position in the log file

while (true) {
    // Clear file status cache
    clearstatcache();
    
    // Check if log file exists and get its size
    if (file_exists(TEMP_LOG_FILE)) {
        $size = filesize(TEMP_LOG_FILE);
        
        // If the file has grown, read the new content
        if ($size > $pos) {
            $fh = fopen(TEMP_LOG_FILE, "r");
            fseek($fh, $pos); // Move to the last position we read
            
            // Read each new line
            while (($line = fgets($fh)) !== false) {
                // Output the line to console
                echo $line;
                
                // Check for tunnel URL in the line
                if (preg_match('/https:\/\/([a-zA-Z0-9-]+)\.trycloudflare\.com/', $line, $matches)) {
                    $tunnel_url = $matches[0];
                    $subdomain  = $matches[1];
                    
                    // Process the new tunnel URL
                    process_tunnel_url($tunnel_url, $subdomain, $sender_email, $app_password, $receiver_emails);
                }
            }
            
            // Update our position in the file
            $pos = ftell($fh);
            fclose($fh);
        }
    }
    
    // Sleep for a short time to prevent high CPU usage
    usleep(200000); // 0.2 seconds
}