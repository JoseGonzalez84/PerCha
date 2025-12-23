<?php
/**
 * PERsonal CHAT
 *
 * Chat básico con OpenRouter
 */
require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/percha.class.php';

$dotenv = Dotenv\Dotenv::createImmutable(__DIR__);
$dotenv->load();

$arguments = getopt("q:m:ha", ["question:", "model:", "help", "availables"]);
// Configuración
$availables = $arguments['a'] ?? $arguments['availables'] ?? '';
$pregunta = $arguments['q'] ?? $arguments['question'] ?? '';

if (empty($pregunta) === true) {
    echo "No hay pregunta. Finalizado.\n\n";
    exit;
}

$chatBot = new Percha();
$chatBot->ask($pregunta);

/*
    if ($resultado['tokens']) {
        echo "Tokens utilizados:\n";
        echo "- Prompt: " . $resultado['tokens']['prompt_tokens'] . "\n";
        echo "- Respuesta: " . $resultado['tokens']['completion_tokens'] . "\n";
        echo "- Total: " . $resultado['tokens']['total_tokens'] . "\n";
    }
    */