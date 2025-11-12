<?php
// Define o fuso horário, crucial para salvar na hora correta
// (Visto que monx.php também usa)
date_default_timezone_set('America/Sao_Paulo');

// O __DIR__ significa "nesta mesma pasta".
$sqlite_path = __DIR__ . '/status.sqlite';

// =================================================================
// --- INÍCIO: CREDENCIAIS (JÁ PREENCHIDAS) ---
// =================================================================

// 1. Banco Principal (MySQL/MariaDB) - (Encontrado em conex.php)
$mysql_host = '10.100.59.238';        //
$mysql_db   = 'w09389031000150';     //
$mysql_user = 'usr_verotec';           //
$mysql_pass = 'lTeIB0Kxs5xx';          //
$mysql_dsn  = "mysql:host=$mysql_host;dbname=$mysql_db;charset=utf8";

// 2. Novo Banco (PostgreSQL) - (Informações do Save in Cloud)
$pgsql_host = '200.229.76.154'; // <--- Seu IP Público
$pgsql_port = '5432';          // <--- Porta Padrão
$pgsql_db   = 'vero';          // <--- Seu banco de dados
$pgsql_user = 'webadmin';      // <--- Seu usuário
$pgsql_pass = 'DIIary37276';   // <--- Sua senha
$pgsql_dsn  = "pgsql:host=$pgsql_host;port=$pgsql_port;dbname=$pgsql_db;user=$pgsql_user;password=$pgsql_pass";

// =================================================================
// --- FIM: CREDENCIAIS ---
// =================================================================

// 1. Validação (Original)
if (!isset($_GET['idrouter']) || empty($_GET['idrouter'])) {
    http_response_code(400);
    echo "Erro: idrouter nao fornecido.";
    exit;
}
$idrouter = $_GET['idrouter'];

// --- TAREFA 1: ATUALIZAR O SQLITE (Para o tempoRealx.php) ---
// (Esta é a lógica original. É a mais crítica para o "tempo real")
try {
    $pdo_sqlite = new PDO('sqlite:' . $sqlite_path);
    $pdo_sqlite->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    // Garante que a tabela exista
    $pdo_sqlite->exec("CREATE TABLE IF NOT EXISTS router_status (
                    router_id TEXT PRIMARY KEY,
                    last_seen TEXT NOT NULL
                )");

    // Insere ou atualiza o registro
    $sql_sqlite = "INSERT INTO router_status (router_id, last_seen)
                   VALUES (:router_id, datetime('now', 'localtime'))
                   ON CONFLICT(router_id)
                   DO UPDATE SET last_seen = datetime('now', 'localtime');";

    $stmt_sqlite = $pdo_sqlite->prepare($sql_sqlite);
    $stmt_sqlite->execute(['router_id' => $idrouter]);

} catch (PDOException $e) {
    // Se o SQLite falhar, é um erro crítico.
    error_log("Erro no checkin (SQLITE): " . $e->getMessage());
    http_response_code(500); // Erro "Erro Interno do Servidor"
    echo "Erro interno do servidor (SQLite).";
    exit; // Para aqui, pois a tarefa principal falhou.
}

// --- TAREFA 2: ATUALIZAR ESTATÍSTICAS NO POSTGRESQL (Para o futuro monx.php) ---
// (Esta tarefa é secundária. Se falhar, nós registramos o erro,
// mas NÃO impedimos o script de retornar "OK" para o roteador)
try {
    // 2.1. Achar o cliente (clibase) no banco MySQL
    $pdo_mysql = new PDO($mysql_dsn, $mysql_user, $mysql_pass);
    $pdo_mysql->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    
    // A tabela é 'operacao_estoque' e o schema 'w09389031000150' como visto em tempoRealx.php
    $sql_mysql = "SELECT clibase FROM w09389031000150.operacao_estoque WHERE est_idrouter = :idrouter LIMIT 1";
    $stmt_mysql = $pdo_mysql->prepare($sql_mysql);
    $stmt_mysql->execute(['idrouter' => $idrouter]);
    $result_mysql = $stmt_mysql->fetch(PDO::FETCH_OBJ);

    if (!$result_mysql) {
        // Roteador não encontrado. Registra o erro e para a TAREFA 2.
        throw new Exception("Router_id $idrouter nao foi encontrado em operacao_estoque.");
    }
    $cliente_base = $result_mysql->clibase;

    // 2.2. Preparar dados para o Postgres
    $data_atual = date('Y-m-d');
    $hora_atual_num = (int)date('G'); // Pega a hora atual como um número (0-23)
    
    // Mapeia a hora 0 para a coluna 'esta_hora24' (exatamente como em monx.php)
    $coluna_hora = ($hora_atual_num == 0) ? 'esta_hora24' : 'esta_hora' . $hora_atual_num;

    // 2.3. Inserir ou Atualizar (UPSERT) no PostgreSQL
    $pdo_pgsql = new PDO($pgsql_dsn);
    $pdo_pgsql->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    // SQL Mágica:
    // 1. Tenta INSERIR uma nova linha (para o primeiro ping do dia)
    // 2. Se a linha (router_id, data_checkin) JÁ EXISTIR (ON CONFLICT):
    // 3. Ele faz um UPDATE, somando +1 apenas na coluna da hora atual.
    $sql_pgsql = "INSERT INTO estatisticas_diarias (router_id, cliente_base, data_checkin, $coluna_hora)
                  VALUES (:router_id, :cliente_base, :data_checkin, 1)
                  ON CONFLICT (router_id, data_checkin)
                  DO UPDATE SET
                      $coluna_hora = estatisticas_diarias.$coluna_hora + 1;";
    
    $stmt_pgsql = $pdo_pgsql->prepare($sql_pgsql);
    $stmt_pgsql->execute([
        'router_id'    => $idrouter,
        'cliente_base' => $cliente_base,
        'data_checkin' => $data_atual
    ]);

} catch (Exception $e) {
    // Se algo der errado na TAREFA 2 (MySQL ou Postgres),
    // apenas registramos o erro e continuamos. O roteador não precisa saber.
    error_log("Erro no checkin (LOG POSTGRESQL): " . $e->getMessage());
}

// --- RESPOSTA FINAL ---
// Se chegamos aqui, a TAREFA 1 (SQLite) foi um sucesso.
http_response_code(200); // Resposta "OK"
echo "OK";

?>