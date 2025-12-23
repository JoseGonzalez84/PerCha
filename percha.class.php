<?php
/**
 * Clase Percha: encapsula llamadas a la API (métodos preguntaIA y modelsAvailable).
 * Ajusta endpoints/modelos/headers según el fichero index.php real si difieren.
 */

use GuzzleHttp\Client;

//require __DIR__."/database.class.php";

class Percha
{
    //private Database $conn;
    private SQLite3 $dbConn;
    private string  $dbName;
    private string  $apiKey;
    private Client  $httpClient;
    private string  $url;
    private string  $model = '';
    private string  $message = '';
    private array   $models_availables = [];

    /**
     * @param string|null $apiKey    Clave API (si null, toma de ENV OPENAI_API_KEY)
     * @param string      $apiBase   Base URL de la API
     */
    public function __construct(
        ?string $message = null,
        ?string $model = null,
    ) {
        $this->dbName = $_ENV['LOCAL_DB_NAME'];
        $this->apiKey = $_ENV['OPENROUTER_API_KEY'];
        $this->url = $_ENV['OPENROUTER_URL'];
        // Habria que poner un contexto aqui.
        if ($this->checkDb() === false) {
            exit("No database. PerCha cant continue");
        }

        $this->httpClient = new Client();
        $this->dbConn = new SQLite3($this->dbName);
        $this->models_availables = $this->getModels();
        if (!empty($this->models_availables) && isset($this->models_availables[0]['code'])) {
            $this->model = $this->models_availables[0]['code'];
        }
    }

    private function checkDb(): bool
    {
        return file_exists($this->dbName);
    }


    private function query(string $query): mixed
    {
        return $this->dbConn->query($query);

    }

    /**
     * Get one row
     *
     * @param SQLite3Result $result Resultado de SQLite para procesar.
     *
     * @return array
     */
    private function getRow(SQLite3Result $result): ?array
    {
        $output = $result->fetchArray(SQLITE3_ASSOC);
        $result->finalize();
        return $output;
    }

    /**
     * Get multiple rows
     *
     * @param SQLite3Result $result  Resultado de SQLite para procesar.
     * @param array         $columns Columnas que quieres adjuntar.
     *
     * @return array
     */
    private function getRows(SQLite3Result $result, array $columns = []): ?array
    {
        $output = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            if (empty($columns)) {
                $output[] = $row;
            } else {
                $midOutput = [];
                foreach ($columns as $column) {
                    if (isset($row[$column])) {
                        $midOutput[$column] = $row[$column];
                    }
                }
                $output[] = $midOutput;
            }
        }
        $result->finalize();
        return $output;
    }

    public function getConversations(string $by = '', string $value = ''): ?array
    {
        $query = "SELECT * FROM conversations";
        if (empty($by) === false && empty($value) === false) {
            $query .= " WHERE $by = $value;";
        }
        $result = $this->query($query);
        return $this->getRow($result);
    }

    public function getModels(): ?array
    {
        $result = $this->query("SELECT * FROM models");
        return $this->getRows($result, ['id', 'name', 'code']);
    }

    public function insert(string $table, array $data): bool
    {
        $fields = [];
        $values = [];
        $types = [];
        $fieldsList = [];
        $valuesList = [];
        foreach ($data as $subset) {
            $valuesList[] = ":".$subset[0];
            $fields[] = $subset[0];
            $values[] = $subset[1];
            $types[] = $subset[2];
        }

        $fieldsText = implode(', ', $fields);
        $valuesText = implode(', ', $valuesList);

        $stmt = $this->dbConn->prepare("INSERT INTO $table ($fieldsText) VALUES ($valuesText);");

        for ($i=0; $i < count($data); $i++) {
            $stmt->bindValue(":".$fields[$i], $values[$i], $types[$i] ?? SQLITE3_TEXT);
        }

        return false !== $stmt->execute();
    }

    private function getMessages(int $conversations_id = 1): ?array
    {
        $statement = $this->dbConn->prepare('SELECT * FROM messages WHERE conversations_id = :conversations_id;');
        $statement->bindValue(':conversations_id', $conversations_id);
        $result = $statement->execute();
        return $this->getRows($result, ['id', 'role', 'message']);
    }


    private function saveMessage(array $data): bool
    {
        $messageData = [
            [ 'conversations_id', 1, SQLITE3_INTEGER ],
            [ 'role', $data['role'], SQLITE3_TEXT ],
            [ 'message', $data['message'], SQLITE3_TEXT ],
            [ 'tokens', $data['tokens'], SQLITE3_INTEGER ],
        ];

        return $this->insert('messages', $messageData);
    }

    public function setModel(string $model): void
    {
        if (in_array($model, $this->models_availables)) {
            $this->model = $this->models_availables[$model];
        } else {
            $this->model = $this->models_availables['default'];
            //exit("No model selected.");
        }
    }

    public function ask(?string $message): void
    {
        $lastestMessages = $this->getMessages(1);

        $data['model'] = $this->model;

        foreach ($lastestMessages as $messages) {
            $data['messages'][] = [
                'role' => $messages['role'],
                'content' => $messages['message'],
            ];
        }

        $data['messages'][] = [
            'role' => 'user',
            'content' => $message ?? $this->message,
        ];

        if (empty($this->apiKey)) {
            var_dump(['error' => 'Missing API key (OPENROUTER_API_KEY)']);
            return;
        }

        $headers = [
            'Authorization' => 'Bearer ' . $this->apiKey,
            'Content-Type' => 'application/json',
            'Referer' => 'http://localhost',
            'X-Title' => 'Mi Chat PHP',
            'User-Agent' => 'PerchaClient/1.0'
        ];

        try {
            $response = $this->httpClient->request(
                'POST',
                $this->url,
                [
                    'json' => $data,
                    'headers' => $headers,
                    'timeout' => 30
                ]
            );

            $body = (string)$response->getBody();
            $decoded = json_decode($body, true);
            if ($decoded === null) {
                var_dump(['raw' => $body]);
            } else {
                $data['message'] = $decoded['choices'][0]['message']['content'];
                $data['role'] = $decoded['choices'][0]['message']['role'];
                $data['tokens'] = $decoded['usage'];
                $this->saveMessage($data);
                echo "\nRespuesta: \n".$data['message']."\n";
            }
        } catch (\GuzzleHttp\Exception\ClientException $e) {
            $res = $e->getResponse();
            $body = $res ? (string)$res->getBody() : $e->getMessage();
            $status = $res ? $res->getStatusCode() : null;
            var_dump(['error' => 'ClientException', 'status' => $status, 'body' => $body]);
        } catch (\Exception $e) {
            var_dump(['error' => $e->getMessage()]);
        }
    }

    /**
     * Realiza una pregunta a la IA (Chat Completions).
     * @param string|array $prompt  Texto del prompt o array de mensajes para chat
     * @param array $opts           Opciones: model, temperature, max_tokens, messages (si quiere pasar mensajes completos)
     * @return array                Decodificado JSON de la respuesta o ['error'=>...]
     */
    public function preguntaIA($prompt, array $opts = []): array
    {
        /*
        $model = $opts['model'] ?? 'gpt-3.5-turbo';
        $temperature = $opts['temperature'] ?? 0.7;
        $max_tokens = $opts['max_tokens'] ?? 150;

        // Si se pasan mensajes completos, úsalos; si no, construye uno con el prompt
        if (!empty($opts['messages']) && is_array($opts['messages'])) {
            $messages = $opts['messages'];
        } else {
            $content = is_array($prompt) ? json_encode($prompt) : (string)$prompt;
            $messages = [
                ['role' => 'user', 'content' => $content]
            ];
        }

        $payload = [
            'model' => $model,
            'messages' => $messages,
            'temperature' => $temperature,
            'max_tokens' => $max_tokens
        ];
        */
        //$url = $this->apiBase . '/chat/completions';
        //return $this->request('POST', $url, $payload);

        return [];
    }
    /**
     * Helper para llamadas HTTP con cURL.
     * @param string $method GET|POST
     * @param string $url
     * @param array|null $data
     * @return array
     */
    private function request(string $method, string $url, ?array $data = null): array
    {
        $ch = curl_init();
        $headers = [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $this->apiKey
        ];

        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);

        if (strtoupper($method) === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
        }

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($response === false) {
            return ['error' => 'cURL error: ' . $err];
        }

        $decoded = json_decode($response, true);
        if ($decoded === null) {
            return ['error' => 'Invalid JSON response', 'raw' => $response, 'http_code' => $httpCode];
        }

        if ($httpCode >= 400) {
            return ['error' => $decoded, 'http_code' => $httpCode];
        }

        return $decoded;
    }
}