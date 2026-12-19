
<?php
// ============================================================
// GESTÃO DE QR CODES
// Arquivo principal: index.php
// Base de dados existente: registros.json
// ============================================================

$arquivo = __DIR__ . '/registros.json';

function responder($dados, $status = 200) {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($dados, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function lerRegistros($arquivo) {
    if (!is_file($arquivo)) return [];
    $fp = fopen($arquivo, 'r');
    if (!$fp) return [];
    if (!flock($fp, LOCK_SH)) {
        fclose($fp);
        return [];
    }
    $conteudo = stream_get_contents($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    $dados = json_decode($conteudo ?: '[]', true);
    return is_array($dados) ? $dados : [];
}

function salvarRegistros($arquivo, $registros) {
    $fp = fopen($arquivo, 'c+');
    if (!$fp) return false;
    if (!flock($fp, LOCK_EX)) {
        fclose($fp);
        return false;
    }
    $json = json_encode($registros, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    rewind($fp);
    ftruncate($fp, 0);
    $ok = $json !== false && fwrite($fp, $json) !== false;
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    return $ok;
}

function novoRegistro($codigo) {
    return [
        'id' => uniqid('QR_', true),
        'codigo' => $codigo,
        'data' => date('d/m/Y'),
        'horario' => date('H:i:s'),
        'data_hora' => date('Y-m-d H:i:s')
    ];
}

$acao = $_GET['acao'] ?? '';

if ($acao === 'listar') {
    responder(lerRegistros($arquivo));
}

if ($acao === 'exportar') {
    $registros = lerRegistros($arquivo);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="registros.csv"');
    $saida = fopen('php://output', 'w');
    fwrite($saida, "\xEF\xBB\xBF");
    fputcsv($saida, ['id', 'codigo', 'data', 'horario', 'data_hora'], ';');
    foreach ($registros as $r) {
        fputcsv($saida, [
            $r['id'] ?? '',
            $r['codigo'] ?? '',
            $r['data'] ?? '',
            $r['horario'] ?? '',
            $r['data_hora'] ?? ''
        ], ';');
    }
    fclose($saida);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $acao === 'salvar') {
    $in = json_decode(file_get_contents('php://input'), true);
    $codigo = trim((string)($in['codigo'] ?? ''));
    if ($codigo === '' || strlen($codigo) > 10000) {
        responder(['sucesso' => false, 'mensagem' => 'Código inválido.'], 400);
    }
    $registros = lerRegistros($arquivo);
    $registro = novoRegistro($codigo);
    $registros[] = $registro;
    if (!salvarRegistros($arquivo, $registros)) {
        responder(['sucesso' => false, 'mensagem' => 'Não foi possível salvar o registro.'], 500);
    }
    responder(['sucesso' => true, 'registro' => $registro]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $acao === 'excluir') {
    $in = json_decode(file_get_contents('php://input'), true);
    $id = (string)($in['id'] ?? '');
    if ($id === '') responder(['sucesso' => false, 'mensagem' => 'Identificador inválido.'], 400);
    $registros = lerRegistros($arquivo);
    $antes = count($registros);
    $registros = array_values(array_filter($registros, fn($r) => (string)($r['id'] ?? '') !== $id));
    if ($antes === count($registros)) {
        responder(['sucesso' => false, 'mensagem' => 'Registro não encontrado.'], 404);
    }
    if (!salvarRegistros($arquivo, $registros)) {
        responder(['sucesso' => false, 'mensagem' => 'Não foi possível excluir o registro.'], 500);
    }
    responder(['sucesso' => true]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $acao === 'importar') {
    if (!isset($_FILES['arquivo']) || $_FILES['arquivo']['error'] !== UPLOAD_ERR_OK) {
        responder(['sucesso' => false, 'mensagem' => 'Selecione um CSV válido.'], 400);
    }
    if ($_FILES['arquivo']['size'] > 10 * 1024 * 1024) {
        responder(['sucesso' => false, 'mensagem' => 'O arquivo excede 10 MB.'], 400);
    }
    if (strtolower(pathinfo($_FILES['arquivo']['name'], PATHINFO_EXTENSION)) !== 'csv') {
        responder(['sucesso' => false, 'mensagem' => 'O arquivo precisa ter extensão CSV.'], 400);
    }
    $fp = fopen($_FILES['arquivo']['tmp_name'], 'r');
    if (!$fp) responder(['sucesso' => false, 'mensagem' => 'Não foi possível abrir o CSV.'], 400);
    $primeira = fgets($fp);
    if ($primeira === false) {
        fclose($fp);
        responder(['sucesso' => false, 'mensagem' => 'CSV vazio.'], 400);
    }
    $delim = substr_count($primeira, ';') >= substr_count($primeira, ',') ? ';' : ',';
    rewind($fp);
    $cab = fgetcsv($fp, 0, $delim);
    if (!$cab) {
        fclose($fp);
        responder(['sucesso' => false, 'mensagem' => 'Cabeçalho inválido.'], 400);
    }
    $cab[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$cab[0]);
    $cab = array_map(fn($v) => strtolower(trim((string)$v)), $cab);
    $idx = array_search('codigo', $cab, true);
    if ($idx === false) {
        fclose($fp);
        responder(['sucesso' => false, 'mensagem' => 'O CSV precisa ter uma coluna chamada codigo.'], 400);
    }
    $novos = [];
    while (($linha = fgetcsv($fp, 0, $delim)) !== false) {
        $codigo = trim((string)($linha[$idx] ?? ''));
        if ($codigo === '' || strlen($codigo) > 10000) continue;
        $novos[] = novoRegistro($codigo);
        if (count($novos) > 50000) {
            fclose($fp);
            responder(['sucesso' => false, 'mensagem' => 'Limite de 50 mil linhas excedido.'], 400);
        }
    }
    fclose($fp);
    $registros = array_merge(lerRegistros($arquivo), $novos);
    if (!salvarRegistros($arquivo, $registros)) {
        responder(['sucesso' => false, 'mensagem' => 'Falha ao gravar a importação.'], 500);
    }
    responder(['sucesso' => true, 'quantidade' => count($novos)]);
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="theme-color" content="#f5f7fa">
<title>Gestão de QR Codes</title>

<script src="https://unpkg.com/html5-qrcode"></script>

<!-- Biblioteca QRCode.js com carregamento alternativo -->
<script>
window.qrCodeLibraryPromise = new Promise((resolve, reject) => {
    const urls = [
        'https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js',
        'https://cdn.jsdelivr.net/npm/qrcodejs@1.0.0/qrcode.min.js'
    ];
    let tentativa = 0;

    function carregarProxima() {
        if (tentativa >= urls.length) {
            reject(new Error('Não foi possível carregar a biblioteca QR Code. Verifique a conexão com a internet ou o bloqueio de CDN.'));
            return;
        }
        const script = document.createElement('script');
        script.src = urls[tentativa++];
        script.async = true;
        script.onload = () => {
            if (typeof window.QRCode === 'function') {
                console.log('Biblioteca QRCode.js carregada:', script.src);
                resolve(window.QRCode);
            } else {
                script.remove();
                carregarProxima();
            }
        };
        script.onerror = () => {
            script.remove();
            carregarProxima();
        };
        document.head.appendChild(script);
    }
    carregarProxima();
});
</script>

<script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js"></script>

<style>
:root {
    --bg:#f5f7fa;--surface:#fff;--surface-soft:#f8fafc;--text:#202938;
    --muted:#687588;--line:#e5eaf0;--primary:#245b8f;--primary-hover:#194873;
    --primary-soft:#eaf2f9;--success:#168454;--success-soft:#e8f6ef;
    --danger:#c4444d;--danger-soft:#fff0f0;--shadow:0 5px 20px rgba(31,48,70,.055);
    --input:#fff;--focus:rgba(36,91,143,.18);
}
body.dark {
    --bg:#141a22;--surface:#1d2631;--surface-soft:#232e3b;--text:#edf2f7;
    --muted:#a5b0bf;--line:#344151;--primary:#78addb;--primary-hover:#9ac5e8;
    --primary-soft:#263c50;--success:#69d5a0;--success-soft:#203d32;
    --danger:#ff858b;--danger-soft:#42292e;--shadow:0 6px 22px rgba(0,0,0,.16);
    --input:#202b37;--focus:rgba(120,173,219,.2);
}
*{box-sizing:border-box}
html{scroll-behavior:smooth}
body{margin:0;padding:28px 18px 50px;background:var(--bg);color:var(--text);font-family:Inter,ui-sans-serif,system-ui,-apple-system,"Segoe UI",sans-serif;transition:background .2s,color .2s}
button,input{font:inherit}
.app{max-width:1120px;margin:0 auto}
.topbar{display:flex;justify-content:space-between;align-items:center;gap:18px;margin-bottom:25px}
.brand{display:flex;align-items:center;gap:13px}
.brand-mark{width:43px;height:43px;border-radius:12px;background:var(--primary-soft);color:var(--primary);display:grid;place-items:center;font-size:23px}
.brand h1{font-size:22px;letter-spacing:-.45px;margin:0 0 4px}
.brand p{margin:0;color:var(--muted);font-size:13px}
.top-actions{display:flex;gap:9px;align-items:center}
.icon-btn{width:40px;height:40px;border:1px solid var(--line);border-radius:10px;background:var(--surface);color:var(--text);cursor:pointer;font-size:17px}
.intro{display:flex;justify-content:space-between;align-items:flex-end;gap:16px;margin:0 0 18px}
.intro h2{font-size:19px;margin:0 0 5px;letter-spacing:-.25px}
.intro p{margin:0;color:var(--muted);font-size:13px;line-height:1.5}
.live-pill{display:inline-flex;align-items:center;gap:7px;padding:7px 10px;border-radius:99px;background:var(--success-soft);color:var(--success);font-size:11px;font-weight:700;white-space:nowrap}
.live-dot{width:7px;height:7px;background:currentColor;border-radius:50%}
.stats{display:grid;grid-template-columns:repeat(3,1fr);gap:14px;margin-bottom:18px}
.stat,.panel{background:var(--surface);border:1px solid var(--line);border-radius:14px;box-shadow:var(--shadow)}
.stat{padding:17px 19px}
.stat-top{display:flex;justify-content:space-between;align-items:center;color:var(--muted);font-size:12px}
.stat-icon{width:30px;height:30px;border-radius:9px;background:var(--surface-soft);display:grid;place-items:center;font-size:15px}
.stat strong{display:block;font-size:26px;letter-spacing:-.7px;margin-top:9px;font-weight:700}
.stat small{display:block;color:var(--muted);font-size:11px;margin-top:3px}
.layout{display:grid;grid-template-columns:minmax(0,1.04fr) minmax(0,.96fr);gap:17px;align-items:start}
.panel{padding:20px;margin-bottom:17px}
.panel-head{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;margin-bottom:15px}
.panel-title{font-size:15px;font-weight:700;margin:0 0 5px}
.panel-desc{font-size:12px;line-height:1.5;color:var(--muted);margin:0}
.step{font-size:10px;font-weight:800;color:var(--primary);background:var(--primary-soft);padding:5px 8px;border-radius:6px;white-space:nowrap}
.scanner-wrap{border:1px dashed var(--line);border-radius:12px;background:var(--surface-soft);padding:12px}
#reader{width:100%;max-width:440px;margin:0 auto}
#reader video{border-radius:9px}
.scanner-status{display:flex;gap:8px;align-items:center;justify-content:center;text-align:center;margin-top:12px;color:var(--muted);font-size:12px;line-height:1.45}
.scanner-help{margin:13px 0 0;padding:11px 12px;background:var(--primary-soft);color:var(--muted);border-radius:9px;font-size:11px;line-height:1.55}
.scanner-help strong{color:var(--text)}
.notice{display:none;margin-top:12px;padding:11px 13px;border-radius:9px;background:var(--success-soft);color:var(--success);font-size:12px;line-height:1.4}
.manual-row{display:flex;gap:8px;margin-top:13px}
.field{width:100%;min-width:0;padding:10px 12px;border:1px solid var(--line);border-radius:9px;background:var(--input);color:var(--text);font-size:12px;outline:none}
.field:focus{border-color:var(--primary);box-shadow:0 0 0 3px var(--focus)}
.btn{display:inline-flex;justify-content:center;align-items:center;gap:7px;border:1px solid transparent;border-radius:9px;padding:10px 13px;background:var(--primary);color:#fff;font-size:12px;font-weight:650;cursor:pointer;transition:.15s;white-space:nowrap}
.btn:hover{filter:brightness(.96);transform:translateY(-1px)}
.btn:disabled{opacity:.55;cursor:wait;transform:none}
.btn.secondary{background:var(--surface);color:var(--text);border-color:var(--line)}
.btn.soft{background:var(--primary-soft);color:var(--primary);border-color:transparent}
.btn.danger{background:var(--danger-soft);color:var(--danger);border-color:transparent}
.btn.small{padding:7px 9px;font-size:11px}
.btn-block{width:100%}
.toolbar{display:flex;flex-wrap:wrap;gap:8px;margin-bottom:13px}
.search-wrap{position:relative;flex:1;min-width:190px}
.search-wrap .field{padding-left:34px}
.search-icon{position:absolute;left:12px;top:9px;color:var(--muted);font-size:13px;pointer-events:none}
.table-wrap{overflow:auto;border:1px solid var(--line);border-radius:10px}
table{width:100%;border-collapse:collapse;font-size:12px;min-width:560px}
th{background:var(--surface-soft);color:var(--muted);font-size:10px;text-transform:uppercase;letter-spacing:.45px;font-weight:700}
th,td{text-align:left;padding:12px 11px;border-bottom:1px solid var(--line);vertical-align:middle}
tbody tr:last-child td{border-bottom:0}
tbody tr:hover{background:var(--surface-soft)}
td.code{font-weight:650;overflow-wrap:anywhere;max-width:240px}
.muted{color:var(--muted)}
.empty{text-align:center;color:var(--muted);padding:25px}
.row-actions{display:flex;gap:6px}
.icon-action{width:30px;height:30px;border:1px solid var(--line);border-radius:7px;background:var(--surface);color:var(--muted);cursor:pointer}
.icon-action:hover{color:var(--danger);border-color:var(--danger)}
.table-foot{display:flex;justify-content:space-between;gap:10px;align-items:center;margin-top:11px;color:var(--muted);font-size:11px}
.import-message{font-size:11px;color:var(--success);margin:0 0 10px;min-height:14px}
.guide{display:grid;grid-template-columns:repeat(3,1fr);gap:10px;margin-top:15px}
.guide-item{padding:11px;background:var(--surface-soft);border-radius:9px}
.guide-item b{display:block;font-size:11px;margin-bottom:4px}
.guide-item span{display:block;color:var(--muted);font-size:10px;line-height:1.45}
.qr-panel{display:none;margin-top:0}
.qr-toolbar{display:flex;flex-wrap:wrap;gap:8px;margin:14px 0}
.qr-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(185px,1fr));gap:12px}
.qr-card{border:1px solid var(--line);background:var(--surface);border-radius:11px;padding:13px;text-align:center;break-inside:avoid}
.qr-card canvas{display:block;width:150px!important;height:150px!important;max-width:100%;margin:0 auto 9px}
.qr-card-code{font-size:12px;font-weight:750;overflow-wrap:anywhere;margin:5px 0}
.qr-card-meta{font-size:10px;color:var(--muted);line-height:1.5;margin-bottom:10px}
.qr-card .btn{width:100%}
.flash-green{animation:flash .12s ease-in-out 4}
@keyframes flash{0%,100%{background:var(--bg)}50%{background:#39d77b}}
.toast{position:fixed;right:20px;bottom:20px;z-index:50;max-width:min(360px,calc(100vw - 40px));padding:12px 15px;background:#202938;color:#fff;border-radius:10px;box-shadow:0 8px 25px #0002;font-size:12px;opacity:0;transform:translateY(8px);pointer-events:none;transition:.2s}
.toast.show{opacity:1;transform:translateY(0)}
input[type=file]{display:none}
.footer-note{text-align:center;color:var(--muted);font-size:10px;margin-top:12px}
@media(max-width:850px){.layout{grid-template-columns:1fr}.scanner-panel{max-width:none}.guide{grid-template-columns:1fr 1fr 1fr}}
@media(max-width:580px){body{padding:17px 11px 35px}.brand h1{font-size:18px}.brand p{font-size:11px}.brand-mark{width:38px;height:38px}.topbar{margin-bottom:22px}.intro{align-items:flex-start;flex-direction:column}.stats{gap:8px}.stat{padding:13px}.stat strong{font-size:22px}.stat-top{font-size:10px}.stat-icon{width:26px;height:26px}.panel{padding:15px}.guide{grid-template-columns:1fr}.toolbar .btn{flex:1}.manual-row{flex-direction:column}.qr-toolbar .btn{flex:1}}
@media print{
    body{padding:0;background:#fff!important;color:#111!important}
    .app>*:not(#qrPrintSection){display:none!important}
    #qrPrintSection{display:block!important;border:0!important;box-shadow:none!important;padding:0!important;margin:0!important}
    .print-heading{display:block!important;color:#111!important;margin:0 0 14px!important}
    .qr-grid{display:grid!important;grid-template-columns:repeat(3,1fr);gap:10px}
    .qr-card{background:#fff!important;color:#111!important;border:1px solid #bbb!important;border-radius:5px;padding:10px;min-height:205px}
    .qr-card canvas{width:135px!important;height:135px!important}
    .qr-card-meta{color:#444!important}
    .qr-card .btn,.qr-toolbar,.panel-head .step{display:none!important}
}
</style>
</head>

<body>
<div class="app">

<header class="topbar">
    <div class="brand">
        <div class="brand-mark">▦</div>
        <div>
            <h1>Gestão de QR Codes</h1>
            <p>Leitura, consulta e identificação de cadastros</p>
        </div>
    </div>
    <div class="top-actions">
        <button class="icon-btn" id="themeBtn" onclick="alternarTema()" title="Alternar tema" aria-label="Alternar tema">☾</button>
    </div>
</header>

<section class="intro">
    <div>
        <h2>Painel de controle</h2>
        <p>Acompanhe os registros, faça novas leituras e gere etiquetas QR para impressão.</p>
    </div>
    <span class="live-pill"><i class="live-dot"></i> Base conectada</span>
</section>

<section class="stats">
    <article class="stat">
        <div class="stat-top"><span>Registros cadastrados</span><span class="stat-icon">▤</span></div>
        <strong id="total">—</strong>
        <small>Quantidade total na base</small>
    </article>
    <article class="stat">
        <div class="stat-top"><span>Códigos diferentes</span><span class="stat-icon">▦</span></div>
        <strong id="unicos">—</strong>
        <small>Identificadores sem repetição</small>
    </article>
    <article class="stat">
        <div class="stat-top"><span>Última leitura</span><span class="stat-icon">◷</span></div>
        <strong id="ultima" style="font-size:21px">—</strong>
        <small id="ultimaData">Nenhuma leitura recente</small>
    </article>
</section>

<main class="layout">

<section class="panel scanner-panel">
    <div class="panel-head">
        <div>
            <h3 class="panel-title">Leitor de QR Code</h3>
            <p class="panel-desc">Posicione o código dentro da área de leitura para registrar automaticamente.</p>
        </div>
        <span class="step">ETAPA 01</span>
    </div>

    <div class="scanner-wrap">
        <div id="reader"></div>
        <div class="scanner-status" id="status"><span class="live-dot"></span> Preparando câmera...</div>
    </div>

    <div class="notice" id="mensagem" role="status"></div>

    <div class="scanner-help">
        <strong>Dica:</strong> permita o acesso à câmera quando o navegador solicitar. Para usar em outro dispositivo, acesse o sistema por uma conexão HTTPS.
    </div>

    <div class="manual-row">
        <input class="field" id="codigoManual" type="text" placeholder="Ou digite/cole um código manualmente">
        <button class="btn" id="btnManual" onclick="registrarManual()">Adicionar código</button>
    </div>

    <div class="guide">
        <div class="guide-item"><b>1. Posicione</b><span>Enquadre o QR Code na câmera.</span></div>
        <div class="guide-item"><b>2. Aguarde</b><span>O sistema identifica e salva automaticamente.</span></div>
        <div class="guide-item"><b>3. Confirme</b><span>Um sinal visual e sonoro confirma a leitura.</span></div>
    </div>
</section>

<section class="panel history-panel">
    <div class="panel-head">
        <div>
            <h3 class="panel-title">Cadastros e histórico</h3>
            <p class="panel-desc">Consulte os códigos armazenados e gerencie cada registro.</p>
        </div>
        <span class="step">ETAPA 02</span>
    </div>

    <div class="toolbar">
        <div class="search-wrap">
            <span class="search-icon">⌕</span>
            <input class="field" id="busca" type="search" placeholder="Buscar por código ou ID..." oninput="renderizarTabela()">
        </div>
        <button class="btn secondary" onclick="exportarCSV()" title="Exportar base CSV">↓ CSV</button>
    </div>

    <div class="toolbar">
        <button class="btn secondary" onclick="document.getElementById('csvFile').click()">↑ Importar CSV</button>
        <button class="btn soft" onclick="abrirGeradorPDF()">▣ Gerar PDF de QR Codes</button>
        <input type="file" id="csvFile" accept=".csv,text/csv" onchange="importarCSV(event)">
    </div>

    <p class="import-message" id="importMsg" aria-live="polite"></p>

    <div class="table-wrap">
        <table>
            <thead><tr><th>Identificador</th><th>Código</th><th>Data</th><th>Hora</th><th>Ação</th></tr></thead>
            <tbody id="lista"><tr><td colspan="5" class="empty">Carregando registros...</td></tr></tbody>
        </table>
    </div>

    <div class="table-foot">
        <span id="resultadoBusca">Carregando...</span>
        <button class="btn secondary small" onclick="carregarRegistros()">↻ Atualizar</button>
    </div>
</section>

</main>

<section class="panel qr-panel" id="qrPrintSection">
    <div class="panel-head">
        <div>
            <h3 class="panel-title">Etiquetas QR Code</h3>
            <p class="panel-desc">Cada registro da base terá seu próprio QR Code, mesmo que o conteúdo do código se repita.</p>
        </div>
        <span class="step">ETAPA 03</span>
    </div>

    <div class="qr-toolbar">
        <input class="field" style="max-width:260px" id="qrSearch" type="search" placeholder="Filtrar etiquetas..." oninput="filtrarQRs()">
        <button class="btn" id="btnPDF" onclick="gerarPDF()">↓ Baixar PDF para impressão</button>
        <button class="btn secondary" onclick="window.print()">Imprimir página</button>
        <button class="btn secondary" onclick="fecharGerador()">Fechar</button>
    </div>

    <div class="qr-grid" id="qrGrid"></div>
    <p class="footer-note">As etiquetas são geradas a partir dos registros atualmente cadastrados.</p>
</section>

</div>

<div class="toast" id="toast" role="status"></div>

<script>
'use strict';

let scanner = null;
let registrosAtuais = [];
let qrsGerados = [];
const ultimasLeituras = new Map();

function alternarTema() {
    document.body.classList.toggle('dark');
    const escuro = document.body.classList.contains('dark');
    localStorage.setItem('temaEscuro', escuro ? 'sim' : 'nao');
    atualizarTema();
}

function atualizarTema() {
    const escuro = document.body.classList.contains('dark');
    document.getElementById('themeBtn').textContent = escuro ? '☀' : '☾';
    document.getElementById('themeBtn').title = escuro ? 'Ativar tema claro' : 'Ativar tema escuro';
}

if (localStorage.getItem('temaEscuro') === 'sim') {
    document.body.classList.add('dark');
}
atualizarTema();

let toastTimer;
function toast(texto) {
    const el = document.getElementById('toast');
    el.textContent = texto;
    el.classList.add('show');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => el.classList.remove('show'), 2800);
}

function mostrarAviso(texto) {
    const el = document.getElementById('mensagem');
    el.textContent = texto;
    el.style.display = 'block';
}

function piscarTela() {
    document.body.classList.remove('flash-green');
    void document.body.offsetWidth;
    document.body.classList.add('flash-green');
    setTimeout(() => document.body.classList.remove('flash-green'), 500);
}

function emitirSom() {
    try {
        const AudioCtx = window.AudioContext || window.webkitAudioContext;
        if (!AudioCtx) return;
        const ctx = new AudioCtx();
        const osc = ctx.createOscillator();
        const gain = ctx.createGain();
        osc.connect(gain);
        gain.connect(ctx.destination);
        osc.type = 'sine';
        osc.frequency.value = 880;
        gain.gain.setValueAtTime(.13, ctx.currentTime);
        gain.gain.exponentialRampToValueAtTime(.001, ctx.currentTime + .18);
        osc.start();
        osc.stop(ctx.currentTime + .18);
        osc.onended = () => ctx.close();
    } catch (e) {
        console.warn('Áudio indisponível', e);
    }
}

async function registrarCodigo(codigo) {
    codigo = String(codigo || '').trim();
    if (!codigo) return;

    const agora = Date.now();
    if (agora - (ultimasLeituras.get(codigo) || 0) < 2200) return;
    ultimasLeituras.set(codigo, agora);

    document.getElementById('status').textContent = 'Salvando código identificado...';

    try {
        const r = await fetch('?acao=salvar', {
            method:'POST',
            headers:{'Content-Type':'application/json'},
            body:JSON.stringify({codigo})
        });
        const d = await r.json();
        if (!r.ok || !d.sucesso) throw new Error(d.mensagem || 'Não foi possível salvar.');
        piscarTela();
        emitirSom();
        mostrarAviso('✓ Registro salvo com sucesso: ' + codigo);
        document.getElementById('status').textContent = 'Leitura confirmada. Aponte para o próximo QR Code.';
        await carregarRegistros();
    } catch (e) {
        document.getElementById('status').textContent = 'Não foi possível salvar o código.';
        mostrarAviso('Atenção: ' + e.message);
        ultimasLeituras.delete(codigo);
    }
}

function registrarManual() {
    const input = document.getElementById('codigoManual');
    const codigo = input.value.trim();
    if (!codigo) {
        input.focus();
        toast('Digite um código antes de adicionar.');
        return;
    }
    registrarCodigo(codigo).then(() => input.value = '');
}

document.getElementById('codigoManual').addEventListener('keydown', e => {
    if (e.key === 'Enter') registrarManual();
});

async function iniciarScanner() {
    if (typeof Html5Qrcode === 'undefined') {
        document.getElementById('status').textContent = 'Biblioteca de leitura indisponível. Verifique sua conexão com a internet.';
        return;
    }
    scanner = new Html5Qrcode('reader');
    try {
        await scanner.start(
            {facingMode:'environment'},
            {fps:10, qrbox:{width:245,height:245}},
            texto => registrarCodigo(texto),
            () => {}
        );
        document.getElementById('status').textContent = 'Câmera ativa. Aponte para um QR Code.';
    } catch (e) {
        document.getElementById('status').textContent = 'Câmera não iniciada. Autorize o acesso ou utilize HTTPS/localhost.';
    }
}

async function carregarRegistros() {
    try {
        const r = await fetch('?acao=listar', {cache:'no-store'});
        if (!r.ok) throw new Error('Falha ao consultar a base.');
        const dados = await r.json();
        registrosAtuais = Array.isArray(dados) ? dados : [];
        atualizarIndicadores();
        renderizarTabela();
    } catch (e) {
        console.error(e);
        document.getElementById('lista').innerHTML = '<tr><td colspan="5" class="empty">Não foi possível carregar os registros.</td></tr>';
    }
}

function atualizarIndicadores() {
    const codigos = new Set(registrosAtuais.map(r => String(r.codigo ?? '')).filter(Boolean));
    document.getElementById('total').textContent = registrosAtuais.length.toLocaleString('pt-BR');
    document.getElementById('unicos').textContent = codigos.size.toLocaleString('pt-BR');
    const ultimo = registrosAtuais[registrosAtuais.length - 1];
    document.getElementById('ultima').textContent = ultimo?.horario || '—';
    document.getElementById('ultimaData').textContent = ultimo?.data || 'Nenhuma leitura registrada';
}

function renderizarTabela() {
    const termo = document.getElementById('busca').value.trim().toLocaleLowerCase('pt-BR');
    const filtrados = [...registrosAtuais].reverse().filter(r =>
        String(r.codigo ?? '').toLocaleLowerCase('pt-BR').includes(termo) ||
        String(r.id ?? '').toLocaleLowerCase('pt-BR').includes(termo)
    );
    const tbody = document.getElementById('lista');
    tbody.innerHTML = '';

    if (!filtrados.length) {
        tbody.innerHTML = `<tr><td colspan="5" class="empty">${registrosAtuais.length ? 'Nenhum resultado para esta busca.' : 'Nenhum cadastro encontrado na base.'}</td></tr>`;
    } else {
        filtrados.forEach(reg => {
            const tr = document.createElement('tr');
            [reg.id, reg.codigo, reg.data, reg.horario].forEach((valor, i) => {
                const td = document.createElement('td');
                td.textContent = valor ?? '';
                if (i === 1) td.className = 'code';
                if (i === 0) td.className = 'muted';
                tr.appendChild(td);
            });
            const td = document.createElement('td');
            const actions = document.createElement('div');
            actions.className = 'row-actions';

            const qrBtn = document.createElement('button');
            qrBtn.className = 'icon-action';
            qrBtn.title = 'Ver QR Code deste registro';
            qrBtn.textContent = '▦';
            qrBtn.onclick = () => abrirQRIndividual(reg);

            const delBtn = document.createElement('button');
            delBtn.className = 'icon-action';
            delBtn.title = 'Excluir registro';
            delBtn.textContent = '⌫';
            delBtn.onclick = () => excluirRegistro(reg.id);

            actions.append(qrBtn, delBtn);
            td.appendChild(actions);
            tr.appendChild(td);
            tbody.appendChild(tr);
        });
    }
    document.getElementById('resultadoBusca').textContent = `${filtrados.length} de ${registrosAtuais.length} registro(s)`;
}

async function excluirRegistro(id) {
    if (!confirm('Deseja realmente excluir este registro?')) return;
    try {
        const r = await fetch('?acao=excluir', {
            method:'POST',
            headers:{'Content-Type':'application/json'},
            body:JSON.stringify({id})
        });
        const d = await r.json();
        if (!r.ok || !d.sucesso) throw new Error(d.mensagem || 'Falha ao excluir.');
        await carregarRegistros();
        toast('Registro excluído.');
    } catch (e) {
        toast(e.message);
    }
}

function exportarCSV() {
    window.location.href = '?acao=exportar';
}

async function importarCSV(event) {
    const file = event.target.files[0];
    if (!file) return;
    if (!confirm('Importar os códigos deste CSV? Os registros atuais serão preservados e os novos serão acrescentados.')) {
        event.target.value = '';
        return;
    }
    const msg = document.getElementById('importMsg');
    msg.textContent = 'Importando arquivo...';
    const fd = new FormData();
    fd.append('arquivo', file);
    try {
        const r = await fetch('?acao=importar', {method:'POST',body:fd});
        const d = await r.json();
        if (!r.ok || !d.sucesso) throw new Error(d.mensagem || 'Falha na importação.');
        msg.textContent = `Importação concluída: ${d.quantidade} registro(s) adicionado(s).`;
        await carregarRegistros();
    } catch (e) {
        msg.textContent = 'Erro: ' + e.message;
    }
    event.target.value = '';
}

function abrirGeradorPDF() {
    if (!registrosAtuais.length) {
        toast('Não há registros para gerar QR Codes.');
        return;
    }
    const section = document.getElementById('qrPrintSection');
    section.style.display = 'block';
    document.getElementById('qrSearch').value = '';
    gerarEtiquetas();
    section.scrollIntoView({behavior:'smooth',block:'start'});
}

function fecharGerador() {
    document.getElementById('qrPrintSection').style.display = 'none';
}

function abrirQRIndividual(registro) {
    document.getElementById('qrPrintSection').style.display = 'block';
    document.getElementById('qrSearch').value = String(registro.codigo || '');
    gerarEtiquetas();
    document.getElementById('qrPrintSection').scrollIntoView({behavior:'smooth'});
}

// Gera o canvas do QR Code usando a biblioteca QRCode.js.
async function criarCanvasQRCode(texto, tamanho = 300) {
    const QRCodeClass = await window.qrCodeLibraryPromise;
    if (typeof QRCodeClass !== 'function') {
        throw new Error('A biblioteca QR Code não disponibilizou o gerador.');
    }

    const areaTemporaria = document.createElement('div');
    areaTemporaria.style.position = 'fixed';
    areaTemporaria.style.left = '-10000px';
    areaTemporaria.style.top = '0';
    areaTemporaria.style.width = tamanho + 'px';
    areaTemporaria.style.height = tamanho + 'px';
    document.body.appendChild(areaTemporaria);

    try {
        new QRCodeClass(areaTemporaria, {
            text:String(texto),
            width:tamanho,
            height:tamanho,
            colorDark:'#000000',
            colorLight:'#FFFFFF',
            correctLevel:QRCodeClass.CorrectLevel.M
        });

        let elemento = null;
        for (let tentativa = 0; tentativa < 40; tentativa++) {
            elemento = areaTemporaria.querySelector('canvas, img');
            if (elemento) break;
            await new Promise(resolve => setTimeout(resolve, 50));
        }

        if (!elemento) throw new Error('A biblioteca não conseguiu desenhar a imagem do QR Code.');

        const canvasFinal = document.createElement('canvas');
        canvasFinal.width = tamanho;
        canvasFinal.height = tamanho;
        const contexto = canvasFinal.getContext('2d');
        contexto.fillStyle = '#FFFFFF';
        contexto.fillRect(0, 0, tamanho, tamanho);

        if (elemento.tagName.toLowerCase() === 'canvas') {
            contexto.drawImage(elemento, 0, 0, tamanho, tamanho);
        } else {
            if (!elemento.complete) {
                await new Promise((resolve, reject) => {
                    elemento.onload = resolve;
                    elemento.onerror = () => reject(new Error('Falha ao carregar a imagem do QR Code.'));
                });
            }
            contexto.drawImage(elemento, 0, 0, tamanho, tamanho);
        }
        return canvasFinal;
    } finally {
        areaTemporaria.remove();
    }
}

// Cria um QR Code individual para cada registro salvo.
async function gerarEtiquetas() {
    const grid = document.getElementById('qrGrid');
    grid.innerHTML = '';
    qrsGerados = [];

    const lista = registrosAtuais.filter(r => String(r.codigo ?? '').trim() !== '');
    if (!lista.length) {
        grid.textContent = 'Não existem códigos válidos para gerar.';
        return;
    }

    const carregando = document.createElement('p');
    carregando.className = 'muted';
    carregando.textContent = `Preparando ${lista.length} QR Code(s)...`;
    grid.appendChild(carregando);

    try {
        await window.qrCodeLibraryPromise;
    } catch (erroBiblioteca) {
        console.error('Erro ao carregar a biblioteca QR Code:', erroBiblioteca);
        grid.innerHTML = '';
        const erro = document.createElement('p');
        erro.className = 'muted';
        erro.textContent = erroBiblioteca.message + ' Se possível, teste em outra rede ou libere o acesso aos endereços cdnjs.cloudflare.com e cdn.jsdelivr.net.';
        grid.appendChild(erro);
        toast('Não foi possível carregar a biblioteca de QR Code.');
        return;
    }

    grid.innerHTML = '';

    for (let i = 0; i < lista.length; i++) {
        const reg = lista[i];
        const card = document.createElement('article');
        card.className = 'qr-card';

        const placeholder = document.createElement('div');
        placeholder.className = 'qr-loading';
        placeholder.textContent = 'Gerando imagem...';
        placeholder.style.minHeight = '150px';
        placeholder.style.display = 'grid';
        placeholder.style.placeItems = 'center';
        placeholder.style.color = 'var(--muted)';

        const code = document.createElement('div');
        code.className = 'qr-card-code';
        code.textContent = String(reg.codigo);

        const meta = document.createElement('div');
        meta.className = 'qr-card-meta';
        meta.textContent = `Registro ${i + 1} · ${reg.data || ''} ${reg.horario || ''}`;

        const id = document.createElement('div');
        id.className = 'qr-card-meta';
        id.textContent = String(reg.id || '');

        const btn = document.createElement('button');
        btn.className = 'btn secondary';
        btn.textContent = '↓ Baixar PNG';
        btn.disabled = true;

        card.append(placeholder, code, meta, id, btn);
        grid.appendChild(card);

        try {
            const canvas = await criarCanvasQRCode(String(reg.codigo), 300);
            canvas.style.display = 'block';
            canvas.style.width = '150px';
            canvas.style.height = '150px';
            canvas.style.maxWidth = '100%';
            canvas.style.margin = '0 auto 9px';
            placeholder.replaceWith(canvas);

            qrsGerados.push({canvas,registro:reg,card});
            btn.disabled = false;
            btn.onclick = () => baixarPNG(canvas, reg);
        } catch (erro) {
            console.error('Erro ao gerar QR Code do registro:', reg, erro);
            placeholder.textContent = 'Não foi possível gerar este QR Code.';
            meta.textContent = 'Erro: ' + (erro.message || 'falha desconhecida');
            btn.textContent = 'Falha na geração';
        }
    }

    filtrarQRs();
    toast(`${qrsGerados.length} de ${lista.length} QR Code(s) gerado(s).`);
}

function nomeArquivo(reg) {
    return 'qrcode_' + String(reg.id || reg.codigo || 'registro').replace(/[^a-zA-Z0-9_-]/g, '_') + '.png';
}

function baixarPNG(canvas, reg) {
    const a = document.createElement('a');
    a.href = canvas.toDataURL('image/png');
    a.download = nomeArquivo(reg);
    a.click();
}

function filtrarQRs() {
    const termo = document.getElementById('qrSearch').value.toLocaleLowerCase('pt-BR');
    qrsGerados.forEach(item => {
        const texto = `${item.registro.codigo || ''} ${item.registro.id || ''}`.toLocaleLowerCase('pt-BR');
        item.card.style.display = texto.includes(termo) ? '' : 'none';
    });
}

// PDF A4: 12 etiquetas por página, com a imagem do QR Code de cada cadastro.
async function gerarPDF() {
    if (!qrsGerados.length) {
        toast('Gere os QR Codes antes de criar o PDF.');
        return;
    }
    if (!window.jspdf?.jsPDF) {
        toast('Biblioteca de PDF indisponível. Verifique a conexão com a internet.');
        return;
    }

    const btn = document.getElementById('btnPDF');
    btn.disabled = true;
    btn.textContent = 'Preparando PDF...';

    try {
        const {jsPDF} = window.jspdf;
        const pdf = new jsPDF({orientation:'portrait',unit:'mm',format:'a4'});
        const pageW = 210, pageH = 297;
        const marginX = 12, marginY = 15;
        const gapX = 7, gapY = 7;
        const cols = 3, rows = 4;
        const cellW = (pageW - marginX * 2 - gapX * (cols - 1)) / cols;
        const cellH = (pageH - marginY * 2 - gapY * (rows - 1)) / rows;
        const qrSize = 39;

        const registros = qrsGerados.filter(item => item.card.style.display !== 'none');
        if (!registros.length) throw new Error('Nenhum registro corresponde ao filtro atual.');

        for (let i = 0; i < registros.length; i++) {
            if (i > 0 && i % (cols * rows) === 0) pdf.addPage();

            const item = registros[i];
            const pos = i % (cols * rows);
            const col = pos % cols;
            const row = Math.floor(pos / cols);
            const x = marginX + col * (cellW + gapX);
            const y = marginY + row * (cellH + gapY);

            pdf.setDrawColor(205,213,222);
            pdf.setLineWidth(.25);
            pdf.roundedRect(x,y,cellW,cellH,2,2,'S');

            const img = item.canvas.toDataURL('image/png');
            const qrX = x + (cellW - qrSize) / 2;
            const qrY = y + 7;
            pdf.addImage(img,'PNG',qrX,qrY,qrSize,qrSize);

            pdf.setTextColor(30,40,52);
            pdf.setFont('helvetica','bold');
            pdf.setFontSize(8.5);
            const codigo = String(item.registro.codigo || '');
            const linhas = pdf.splitTextToSize(codigo,cellW-8);
            pdf.text(linhas.slice(0,3),x+cellW/2,qrY+qrSize+6,{align:'center'});

            pdf.setFont('helvetica','normal');
            pdf.setFontSize(6.5);
            pdf.setTextColor(95,105,118);
            const metaY = qrY + qrSize + 6 + (Math.min(linhas.length,3) * 3.5) + 3;
            pdf.text(`Registro ${i+1} · ${item.registro.data || ''} ${item.registro.horario || ''}`,x+cellW/2,metaY,{align:'center'});
            const id = String(item.registro.id || '');
            pdf.text(pdf.splitTextToSize(id,cellW-8).slice(0,2),x+cellW/2,metaY+3.2,{align:'center'});
        }

        pdf.save('qrcodes_registros.pdf');
        toast(`PDF gerado com ${registros.length} etiqueta(s).`);
    } catch (e) {
        console.error(e);
        toast(e.message || 'Não foi possível gerar o PDF.');
    } finally {
        btn.disabled = false;
        btn.textContent = '↓ Baixar PDF para impressão';
    }
}

// Inicialização
carregarRegistros().then(iniciarScanner);
</script>

</body>
</html>

