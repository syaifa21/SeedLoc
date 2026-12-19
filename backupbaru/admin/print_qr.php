<?php
require_once 'config.php';
require_auth();

if (!isset($_POST['qr_ids']) && !isset($_POST['qr_ids_json']) && !isset($_POST['qr_blank_ids'])) {
    die("Tidak ada data QR yang dipilih.");
}

$ids = isset($_POST['qr_ids_json']) ? json_decode($_POST['qr_ids_json'], true) : ($_POST['qr_blank_ids'] ?? $_POST['qr_ids']);
if (empty($ids) || !is_array($ids)) {
    die("Format data QR tidak valid.");
}

if (!function_exists('qr_ensure_schema')) {
    die("File api/qr_helper.php tidak ditemukan. Pastikan folder api ikut ter-upload.");
}
qr_ensure_schema($pdo);

$qrData = [];
if (isset($_POST['qr_projectId']) || isset($_POST['qr_blank_ids'])) {
    // Cetak QR blanko (id = qr_blanks.id). Diverifikasi ke database + project-nya.
    $pidFilter = isset($_POST['qr_projectId']) ? (int)$_POST['qr_projectId'] : null;
    $ids = array_values(array_unique(array_map('intval', $ids)));
    foreach (array_chunk($ids, 1000) as $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '?'));
        $stmt = $pdo->prepare("SELECT id, projectId FROM qr_blanks WHERE id IN ($placeholders)");
        $stmt->execute($chunk);
        foreach ($stmt->fetchAll() as $row) {
            if ($pidFilter !== null && (int)$row['projectId'] !== $pidFilter) continue;
            $qrData[] = ['id' => (int)$row['id'], 'projectId' => (int)$row['projectId'], 't' => qr_token($row['id'], $row['projectId'])];
        }
    }
} else {
    // Cetak QR untuk baris geotag terpilih (mis. bibit yang dipantau khusus).
    // Geotag yang belum punya QR otomatis dibuatkan.
    foreach (qr_ensure_for_geotags($pdo, $ids) as $q) {
        $qrData[] = [
            'id' => $q['qrId'], 'projectId' => $q['projectId'],
            't' => $q['legacy'] ? '' : qr_token($q['qrId'], $q['projectId']),
        ];
    }
}

if (empty($qrData)) {
    die("Data tidak ditemukan.");
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cetak QR Code Blanko</title>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
    <style>
        body { font-family: Arial, sans-serif; background: #f4f6f8; text-align: center; margin: 0; padding: 20px; }
        .grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(180px, 1fr)); gap: 15px; justify-items: center; }
        .qr-card { border: 1px dashed #ccc; padding: 15px; border-radius: 8px; width: 140px; text-align: center; background: #fff; }
        .qr-card h4 { margin: 0 0 10px 0; font-size: 14px; color: #333; }
        .qr-card p { margin: 10px 0 0 0; font-size: 12px; color: #666; }
        .qr-code { margin: 0 auto; width: 128px; height: 128px; }
        .print-btn { padding: 10px 20px; font-size: 16px; background: #1976d2; color: #fff; border: none; border-radius: 4px; cursor: pointer; margin-bottom: 20px; }
        .progress-container { margin: 20px auto; width: 50%; max-width: 400px; background: #e0e0e0; border-radius: 8px; overflow: hidden; display: none; }
        .progress-bar { width: 0%; height: 20px; background: #2E7D32; transition: width 0.2s; }
        @media print {
            .print-btn, .progress-container, #statusText { display: none !important; }
            body { padding: 0; background: #fff; }
            .qr-card { page-break-inside: avoid; border: 1px solid #000; box-shadow: none; }
        }
    </style>
</head>
<body>

    <h2 id="statusText">Mempersiapkan <?= count($qrData) ?> QR Code...</h2>
    <div class="progress-container" id="progressContainer">
        <div class="progress-bar" id="progressBar"></div>
    </div>
    
    <button class="print-btn" id="printBtn" onclick="window.print()" style="display:none;">Cetak QR Code</button>
    
    <div class="grid" id="qrGrid"></div>

    <script>
        const qrData = <?= json_encode($qrData) ?>;
        const total = qrData.length;
        const grid = document.getElementById('qrGrid');
        const progressBar = document.getElementById('progressBar');
        const progressContainer = document.getElementById('progressContainer');
        const statusText = document.getElementById('statusText');
        const printBtn = document.getElementById('printBtn');
        
        progressContainer.style.display = 'block';
        
        let currentIndex = 0;
        const batchSize = 50; 

        function processBatch() {
            let end = Math.min(currentIndex + batchSize, total);
            
            for (let i = currentIndex; i < end; i++) {
                const data = qrData[i];
                const content = JSON.stringify(data.t ? { serverId: data.id, projectId: data.projectId, t: data.t } : { serverId: data.id, projectId: data.projectId });
                
                const card = document.createElement('div');
                card.className = 'qr-card';
                card.innerHTML = `
                    <h4>Project #${data.projectId}</h4>
                    <div class="qr-code" id="qrcode_${data.id}"></div>
                    <p>ID: ${data.id}</p>
                `;
                grid.appendChild(card);
                
                new QRCode(document.getElementById(`qrcode_${data.id}`), {
                    text: content,
                    width: 128,
                    height: 128,
                    colorDark : "#000000",
                    colorLight : "#ffffff",
                    correctLevel : QRCode.CorrectLevel.H
                });
            }
            
            currentIndex = end;
            const percent = Math.round((currentIndex / total) * 100);
            progressBar.style.width = percent + '%';
            statusText.innerText = `Membuat QR Code... ${currentIndex} / ${total} (${percent}%)`;
            
            if (currentIndex < total) {
                setTimeout(processBatch, 10);
            } else {
                statusText.innerText = `Selesai! ${total} QR Code siap dicetak.`;
                progressContainer.style.display = 'none';
                printBtn.style.display = 'inline-block';
                // Trigger print dialog automatically after finishing
                setTimeout(() => window.print(), 500);
            }
        }
        
        setTimeout(processBatch, 100);
    </script>
</body>
</html>
