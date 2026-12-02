<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../config/database.php';

function getEnvVar(string $key, string $envPath): string
{
    if (!empty($_ENV[$key])) {
        return (string)$_ENV[$key];
    }

    $val = getenv($key);
    if ($val !== false && $val !== '') {
        return $val;
    }

    if (is_file($envPath)) {
        $lines = file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || strpos($line, '#') === 0 || strpos($line, '=') === false) {
                continue;
            }
            [$name, $value] = explode('=', $line, 2);
            if (trim($name) === $key) {
                return trim($value, " \t\n\r\0\x0B\"'");
            }
        }
    }

    return '';
}

$resendKey = getEnvVar('RESEND_API_KEY', __DIR__ . '/../../../.env');
if ($resendKey === '') {
    $resendKey = getEnvVar('RESEND_API_KEY', __DIR__ . '/../../.env');
}

define('RESEND_API_KEY', $resendKey);
// Troque para o domínio definitivo quando apontar o DNS do portal
define('APP_URL', 'https://lightslategray-eel-259402.hostingersite.com');

function enviarEmailResend(string $para, string $assunto, string $html): bool
{
    if (RESEND_API_KEY === '') {
        error_log('Erro Resend: RESEND_API_KEY não configurada.');
        return false;
    }

    $payload = json_encode([
        'from'     => 'Portal TSP <nao-responda@notificacoes.tsp.adv.br>',
        'reply_to' => 'tspadvogados@tsp.adv.br',
        'to'       => [$para],
        'subject'  => $assunto,
        'html'     => $html,
    ], JSON_UNESCAPED_UNICODE);

    $ch = curl_init('https://api.resend.com/emails');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . RESEND_API_KEY,
            'Content-Type: application/json',
        ],
        CURLOPT_TIMEOUT        => 10,
    ]);

    $response = curl_exec($ch);
    $curlErr  = curl_error($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode < 200 || $httpCode >= 300) {
        error_log("Erro Resend (HTTP {$httpCode} | cURL: {$curlErr}): " . (string)$response);
        return false;
    }

    return true;
}

$message = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = filter_input(INPUT_POST, 'email', FILTER_VALIDATE_EMAIL);

    if (!$email) {
        $error = 'Por favor, insira um e-mail válido.';
    } else {
        $stmt = $pdo->prepare("SELECT id, name FROM users WHERE email = ? AND active = 1 AND status = 'active'");
        $stmt->execute([$email]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($user) {
            $rawToken = bin2hex(random_bytes(32));
            $tokenHash = hash('sha256', $rawToken);

            $stmt = $pdo->prepare("UPDATE password_resets SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL");
            $stmt->execute([$user['id']]);

            $stmt = $pdo->prepare("
                INSERT INTO password_resets (user_id, token_hash, expires_at) 
                VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 30 MINUTE))
            ");
            $stmt->execute([$user['id'], $tokenHash]);

            $resetLink = rtrim(APP_URL, '/') . "/v4/views/redefinir-senha.php?token=" . urlencode($rawToken);
            $nome = htmlspecialchars((string)($user['name'] ?? 'Usuário'), ENT_QUOTES, 'UTF-8');

            $html = "
                <div style='font-family: sans-serif; color: #1e293b; max-width: 520px; line-height: 1.5;'>
                    <h2 style='color: #183049; margin-bottom: 16px;'>Recuperação de Senha — Portal TSP</h2>
                    <p>Olá, <strong>{$nome}</strong>.</p>
                    <p>Recebemos uma solicitação para redefinir a senha de acesso à sua conta.</p>
                    <p style='margin: 24px 0;'>
                        <a href='{$resetLink}' style='background: #183049; color: #ffffff; padding: 12px 22px; text-decoration: none; border-radius: 6px; font-weight: 600; display: inline-block;'>
                            Redefinir minha senha
                        </a>
                    </p>
                    <p style='font-size: 13px; color: #64748b;'>Este link é válido por <strong>30 minutos</strong> e pode ser utilizado apenas uma vez. Se não efetuou este pedido, ignore este e-mail.</p>
                </div>
            ";

            enviarEmailResend($email, 'Recuperação de Senha — Portal TSP', $html);
        }

        $message = 'Se o e-mail estiver registrado no sistema, você receberá as instruções de redefinição em instantes.';
    }
}
?>
<!doctype html>
<html lang="pt-BR">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <link rel="stylesheet" href="../../assets/portal.css?v=4.2">
    <title>Recuperar Senha — Portal TSP</title>
</head>

<body class="login">
    <section>
        <span>PORTAL TSP</span>
        <h1>Recuperar Senha</h1>
        <p>Informe seu e-mail para receber as instruções.</p>

        <?php if ($message): ?>
            <div class="flash ok"><?= htmlspecialchars($message) ?></div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="flash error"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>

        <form method="post">
            <label>E-mail
                <input type="email" name="email" required autofocus placeholder="seu.email@exemplo.com">
            </label>

            <button style="margin-top: 15px;">Enviar link de recuperação</button>

            <div style="text-align: center; margin-top: 15px;">
                <a href="../../index.php"
                   style="color: #64748b; font-size: 13px; text-decoration: none; font-family: sans-serif; transition: color 0.2s;"
                   onmouseover="this.style.color='#183049'; this.style.textDecoration='underline';"
                   onmouseout="this.style.color='#64748b'; this.style.textDecoration='none';">
                    Voltar para o login
                </a>
            </div>
        </form>
    </section>
</body>

</html>