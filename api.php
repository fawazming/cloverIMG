<?php
header('Content-Type: application/json');

// -------- CONFIG --------
$UPLOAD_DIR = __DIR__ . "/uploads/";
$BASE_URL = "http://localhost/cloverIMG/";

// DB config
$DB_HOST = "localhost";
$DB_NAME = "clover";
$DB_USER = "root";
$DB_PASS = "root";

// ------------------------
// Handle GET request for products list
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
    $limit = isset($_GET['limit']) ? max(1, min(100, (int)$_GET['limit'])) : 10;
    $offset = ($page - 1) * $limit;

    try {
        $pdo = new PDO(
            "mysql:host={$DB_HOST};dbname={$DB_NAME};charset=utf8",
            $DB_USER,
            $DB_PASS,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );

        $stmt = $pdo->prepare("SELECT product_id, product_name, product_image FROM products LIMIT :limit OFFSET :offset");
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        $products = $stmt->fetchAll(PDO::FETCH_ASSOC);
        // var_dump($products);

        $products = array_map(function($product) use ($BASE_URL) {
            return [
                "id" => $product['product_id'],
                "name" => $product['product_name'],
                "image" => $product['product_image'] ? "{$BASE_URL}uploads/" . $product['product_image'] : ""
            ];
        }, $products);

        echo json_encode($products);
        exit;
    } catch (Exception $e) {
        echo json_encode(["error" => "DB fetch failed", "details" => $e->getMessage()]);
        exit;
    }
}

// that send a request to merchants/{merchantId}/items?limit=1000 with header ['Accept: application/json','Authorization: Bearer ' . {accessToken},] on response update where product_id already exists and insert where it does not. The table structure is product_id (string), product_name (string), product_image (string) like Nestle Nido, W4EJHW4C2WAX4, W4EJHW4C2WAX4.jpg All product images should maintain naming convention of {product_id}.jpg

if ($_SERVER['REQUEST_METHOD'] === 'PATCH') {
    $raw = file_get_contents('php://input');
    $payload = json_decode($raw, true);
    if (!is_array($payload)) {
        echo json_encode(["error" => "Invalid JSON body"]);
        exit;
    }

    $accessToken = trim($payload['accessToken'] ?? '');
    $merchantId = trim($payload['merchantId'] ?? '');

    if ($accessToken === '' || $merchantId === '') {
        echo json_encode(["error" => "Missing accessToken or merchantId"]);
        exit;
    }

    // Remote API base (adjust to your actual provider)
    $REMOTE_API_BASE = 'https://api.clover.com/v3';

    $url = rtrim($REMOTE_API_BASE, '/') . "/merchants/{$merchantId}/items?limit=1000";

    // Fetch items from remote API
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            'Accept: application/json',
            'Authorization: Bearer ' . $accessToken
        ],
        CURLOPT_TIMEOUT => 30,
        CURLOPT_FAILONERROR => false
    ]);
    $respBody = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);

    if ($respBody === false || $httpCode >= 400) {
        echo json_encode(["error" => "Remote request failed", "http_code" => $httpCode, "curl_error" => $curlErr, "body" => $respBody]);
        exit;
    }

    $respJson = json_decode($respBody, true);
    if ($respJson === null) {
        echo json_encode(["error" => "Invalid JSON from remote"]);
        exit;
    }

    // Accept either a top-level array or an 'items' property
    $items = [];
    if (isset($respJson['elements']) && is_array($respJson['elements'])) {
        $items = $respJson['elements'];
    } elseif (is_array($respJson)) {
        $items = $respJson;
    } else {
        echo json_encode(["error" => "No items found in remote response"]);
        exit;
    }

    // Ensure upload dir exists
    if (!is_dir($UPLOAD_DIR)) {
        @mkdir($UPLOAD_DIR, 0775, true);
    }

    $inserted = 0;
    $updated = 0;
    $skipped = 0;
    $errors = [];

    try {
        $pdo = new PDO(
            "mysql:host={$DB_HOST};dbname={$DB_NAME};charset=utf8",
            $DB_USER,
            $DB_PASS,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );

        $selectStmt = $pdo->prepare("SELECT COUNT(*) FROM products WHERE product_id = ?");
        $insertStmt = $pdo->prepare("INSERT INTO products (product_id, product_name, product_image) VALUES (?, ?, ?)");
        $updateStmt = $pdo->prepare("UPDATE products SET product_name = ?, product_image = ? WHERE product_id = ?");

        foreach ($items as $itm) {
            // Determine product id and name from common keys
            $rawId = $itm['product_id'] ?? $itm['id'] ?? $itm['sku'] ?? null;
            $rawName = $itm['product_name'] ?? $itm['name'] ?? $itm['title'] ?? null;
            $possibleImage = $itm['image'] ?? $itm['image_url'] ?? $itm['thumbnail'] ?? null;

            if (!$rawId) {
                $skipped++;
                continue;
            }

            $product_id = preg_replace("/[^0-9a-zA-Z_-]/", "", (string)$rawId);
            if ($product_id === '') {
                $skipped++;
                continue;
            }

            $product_name = $rawName !== null ? (string)$rawName : '';

            // product_image must follow {product_id}.jpg
            $imageFilename = $product_id . '.jpg';
            $destination = $UPLOAD_DIR . $imageFilename;

            // Try to fetch remote image if provided
            // if ($possibleImage && is_string($possibleImage) && preg_match('#^https?://#i', $possibleImage)) {
            //     $imgCh = curl_init($possibleImage);
            //     curl_setopt_array($imgCh, [
            //         CURLOPT_RETURNTRANSFER => true,
            //         CURLOPT_FOLLOWLOCATION => true,
            //         CURLOPT_TIMEOUT => 20,
            //     ]);
            //     $imgData = curl_exec($imgCh);
            //     $imgCode = curl_getinfo($imgCh, CURLINFO_HTTP_CODE);
            //     curl_close($imgCh);

            //     if ($imgData !== false && $imgCode >= 200 && $imgCode < 300) {
            //         // Use GD to normalize to JPEG
            //         $imgResource = @imagecreatefromstring($imgData);
            //         if ($imgResource !== false) {
            //             @imagejpeg($imgResource, $destination, 85);
            //             @imagedestroy($imgResource);
            //         } else {
            //             // fallback: save raw if gd failed
            //             @file_put_contents($destination, $imgData);
            //         }
            //     }
            // }

            // Upsert into DB
            $selectStmt->execute([$product_id]);
            $exists = (int)$selectStmt->fetchColumn() > 0;

            if ($exists) {
                $updateStmt->execute([$product_name, $imageFilename, $product_id]);
                $updated++;
            } else {
                $insertStmt->execute([$product_id, $product_name, $imageFilename]);
                $inserted++;
            }
        }

    } catch (Exception $e) {
        echo json_encode(["error" => "DB operation failed", "details" => $e->getMessage()]);
        exit;
    }

    echo json_encode([
        "success" => true,
        "inserted" => $inserted,
        "updated" => $updated,
        "skipped" => $skipped,
        "errors" => $errors
    ]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(["error" => "Invalid request method"]);
    exit;
}
// Validate product ID
if (!isset($_POST['productID']) || empty($_POST['productID'])) {
    echo json_encode(["error" => "Missing productID"]);
    exit;
}
$productID = preg_replace("/[^0-9a-zA-Z_-]/", "", $_POST['productID']);

// Validate file input
if (!isset($_FILES['file'])) {
    echo json_encode(["error" => "No file uploaded"]);
    exit;
}

$file = $_FILES['file'];

// Check upload errors
if ($file['error'] !== UPLOAD_ERR_OK) {
    echo json_encode(["error" => "Upload failed with error code " . $file['error']]);
    exit;
}

// Validate MIME type
$allowed = ["image/jpeg", "image/png", "image/webp"];
if (!in_array($file['type'], $allowed)) {
    echo json_encode(["error" => "Invalid file type"]);
    exit;
}

// Ensure upload directory exists
if (!is_dir($UPLOAD_DIR)) {
    mkdir($UPLOAD_DIR, 0775, true);
}

// Force JPG output name
$extension = ".jpg";
$filename = $productID . $extension;
$destination = $UPLOAD_DIR . $filename;

// Move uploaded file
if (!move_uploaded_file($file['tmp_name'], $destination)) {
    echo json_encode(["error" => "Failed to save file"]);
    exit;
}

// Generate public URL
$imageURL = $filename;

// ------------------------
// Update Database
try {
    $pdo = new PDO(
        "mysql:host={$DB_HOST};dbname={$DB_NAME};charset=utf8",
        $DB_USER,
        $DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );

    $stmt = $pdo->prepare("UPDATE products SET product_image = ? WHERE product_id = ?");
    $stmt->execute([$imageURL, $productID]);

} catch (Exception $e) {
    echo json_encode(["error" => "DB update failed", "details" => $e->getMessage()]);
    exit;
}

// ------------------------
// SUCCESS RESPONSE
echo json_encode([
    "success" => true,
    "productID" => $productID,
    "imageURL" => $imageURL
]);
exit;
?>
