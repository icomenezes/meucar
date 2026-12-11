<?php
/**
 * Exporta todos os dados de UMA empresa (clientes, veiculos, negociacoes, financeiro...)
 * para entregar ao cliente que deixou o sistema.
 *
 * Somente leitura: faz apenas SELECT. Nao altera nada no banco.
 *
 * Uso:
 *   php scripts/exportar-empresa.php <id ou parte do nome> [opcoes]
 *
 * Opcoes:
 *   --listar               mostra o plano (tabelas e filtros) sem exportar nada
 *   --saida=DIR            pasta onde gravar (padrao: pasta temporaria do sistema)
 *   --ini=ARQUIVO          application.ini a usar (padrao: ../application/configs/application.ini)
 *   --env=NOME             secao do ini (padrao: production)
 *   --excluir=t1,t2        tabelas a deixar de fora (alem de "log" e das que parecem backup)
 *   --incluir-backups      exporta tambem tabelas com nome de backup (_bk, _bkp, backup, tmp...)
 *
 * Saida: uma pasta com um CSV por tabela (separador ";", UTF-8 com BOM), um RESUMO.txt
 * e, se a extensao zip do PHP existir, um .xlsx com uma aba por tabela e um .zip de tudo.
 * A ultima linha impressa e "ARQUIVO=<caminho>" (o zip, ou a pasta se nao houver zip).
 *
 * Como as tabelas sao descobertas (nao ha lista fixa):
 *   1. a propria linha em "empresas";
 *   2. toda tabela que tem a coluna id_empresa;
 *   3. tabelas sem id_empresa cujas colunas id_xxx apontam para uma tabela ja incluida
 *      (ex.: fotos_veiculos.id_veiculo -> veiculos), repetindo ate nao achar mais.
 *      id_usuario (dono do registro) tambem liga, como o sistema faz em fluxo_loja e agenda;
 *      colunas de auditoria (id_usuario_alteracao etc.) nao.
 *   4. tabelas de apoio: tabelas globais (modelos, opcionais, origens...) entram so com as
 *      linhas que os dados da empresa referenciam, para os ids terem nome.
 * Colunas de senha/token sao omitidas. Confira o RESUMO.txt antes de entregar.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Somente linha de comando.\n");
}

ini_set('memory_limit', '1024M');
set_time_limit(0);
date_default_timezone_set('America/Sao_Paulo');
error_reporting(E_ALL & ~E_NOTICE & ~E_DEPRECATED);

const LIMITE_LINHAS_EXCEL = 1048576;
const LIMITE_CELULA_EXCEL = 32767;
const TAMANHO_LOTE_IDS = 5000;
const REGEX_COLUNA_EMPRESA = '/^id_empresa$/i';
const REGEX_COLUNA_SENSIVEL = '/(senha|password|passwd|pwd|token|salt|secret)/i';
const REGEX_TABELA_USUARIO = '/^usuarios?$/i';
const REGEX_TABELA_BACKUP = '/(^|_)(bk|bkp|bak|backup|tmp|temp|old|original)(_|\d|$)/i';
// Colunas cujo nome nao bate com o da tabela para a qual apontam (conferido nos models).
// Chave: "coluna" ou "tabela.coluna". Usado so para achar tabelas de apoio, nunca para decidir o que pertence a empresa.
const APELIDOS_APOIO = array(
    'id_modelo' => 'modelos_11',
    'clientes.origem' => 'origem_clientes',
    'fluxo_clientes.origem' => 'origem_clientes',
    'id_origem' => 'origem_clientes',
    'motivo_pre' => 'motivos',
    'id_financeira' => 'financeiras_despachantes',
    'id_despachante' => 'financeiras_despachantes',
);
const REGEX_COLUNA_ID_EMPRESA = '/^(id|cod)_?.*empresa|empresa.*_id$/i';

function falhar($msg, $codigo = 1)
{
    fwrite(STDERR, "ERRO: $msg\n");
    exit($codigo);
}

function info($msg)
{
    fwrite(STDOUT, $msg . "\n");
}

// ---------------------------------------------------------------- argumentos

function lerArgumentos(array $argv)
{
    $opts = array(
        'empresa' => null,
        'listar' => false,
        'saida' => null,
        'ini' => __DIR__ . '/../application/configs/application.ini',
        'env' => 'production',
        'excluir' => array('log'),
        'incluir-backups' => false,
    );
    $livres = array();
    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '--listar') {
            $opts['listar'] = true;
        } elseif ($arg === '--incluir-backups') {
            $opts['incluir-backups'] = true;
        } elseif (preg_match('/^--(saida|ini|env)=(.+)$/', $arg, $m)) {
            $opts[$m[1]] = $m[2];
        } elseif (preg_match('/^--excluir=(.*)$/', $arg, $m)) {
            foreach (explode(',', $m[1]) as $t) {
                if (trim($t) !== '') {
                    $opts['excluir'][] = strtolower(trim($t));
                }
            }
        } elseif (substr($arg, 0, 2) === '--') {
            falhar("opcao desconhecida: $arg");
        } else {
            $livres[] = $arg;
        }
    }
    $opts['empresa'] = trim(implode(' ', $livres));
    if ($opts['empresa'] === '') {
        falhar("informe o id ou parte do nome da empresa.\nUso: php scripts/exportar-empresa.php <id ou nome> [--listar] [--saida=DIR]");
    }
    return $opts;
}

// ---------------------------------------------------------------- banco

function lerConfigBanco($arquivoIni, $env)
{
    if (!is_file($arquivoIni)) {
        falhar("application.ini nao encontrado em $arquivoIni (use --ini=)");
    }
    if (!defined('APPLICATION_PATH')) {
        define('APPLICATION_PATH', dirname(dirname($arquivoIni)));
    }
    // Mesmo modo de leitura do Zend_Config_Ini, para interpretar a senha igual ao sistema.
    $ini = @parse_ini_file($arquivoIni, true);
    if ($ini === false) {
        $ini = @parse_ini_file($arquivoIni, true, INI_SCANNER_RAW);
    }
    if (!is_array($ini)) {
        falhar("nao consegui ler $arquivoIni");
    }
    $secoes = array();
    foreach ($ini as $nome => $valores) {
        if (is_array($valores)) {
            $partes = explode(':', $nome);
            $secoes[trim($partes[0])] = $valores;
        }
    }
    $valores = isset($secoes['production']) ? $secoes['production'] : array();
    if ($env !== 'production') {
        if (!isset($secoes[$env])) {
            falhar("secao [$env] nao existe no ini");
        }
        $valores = array_merge($valores, $secoes[$env]);
    }
    $params = array();
    foreach ($valores as $chave => $valor) {
        if (strpos($chave, 'resources.db.params.') === 0) {
            $params[substr($chave, 20)] = trim((string) $valor, "\"' ");
        }
    }
    if (empty($params['dbname']) || empty($params['username'])) {
        falhar("resources.db.params.* incompleto na secao [$env] do ini");
    }
    return $params;
}

function conectar(array $p)
{
    $dsn = 'mysql:dbname=' . $p['dbname'];
    if (!empty($p['unix_socket'])) {
        $dsn .= ';unix_socket=' . $p['unix_socket'];
    } else {
        $dsn .= ';host=' . (isset($p['host']) ? $p['host'] : 'localhost');
        if (!empty($p['port'])) {
            $dsn .= ';port=' . $p['port'];
        }
    }
    // Sem charset no ini o sistema conecta com o padrao do servidor; fazemos igual
    // para ler os textos exatamente como o sistema os exibe.
    if (!empty($p['charset'])) {
        $dsn .= ';charset=' . $p['charset'];
    }
    try {
        $pdo = new PDO($dsn, $p['username'], isset($p['password']) ? $p['password'] : '', array(
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_STRINGIFY_FETCHES => true,
        ));
    } catch (PDOException $e) {
        falhar('conexao com o banco falhou: ' . $e->getMessage());
    }
    try {
        $pdo->exec('SET SESSION TRANSACTION READ ONLY');
    } catch (PDOException $e) {
        // MySQL antigo: segue sem a trava extra; o script so executa SELECT de qualquer forma.
    }
    return $pdo;
}

function q($nome)
{
    return '`' . str_replace('`', '``', $nome) . '`';
}

/**
 * @return array tabela => array('colunas' => array(nome => tipo), 'pk' => string|null)
 */
function carregarEsquema(PDO $pdo)
{
    $sql = "SELECT c.TABLE_NAME AS tabela, c.COLUMN_NAME AS coluna, c.DATA_TYPE AS tipo, c.COLUMN_KEY AS chave
            FROM information_schema.COLUMNS c
            JOIN information_schema.TABLES t
              ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME
            WHERE c.TABLE_SCHEMA = DATABASE() AND t.TABLE_TYPE = 'BASE TABLE'
            ORDER BY c.TABLE_NAME, c.ORDINAL_POSITION";
    $esquema = array();
    $pks = array();
    foreach ($pdo->query($sql)->fetchAll() as $l) {
        $t = $l['tabela'];
        if (!isset($esquema[$t])) {
            $esquema[$t] = array('colunas' => array(), 'pk' => null);
            $pks[$t] = array();
        }
        $esquema[$t]['colunas'][$l['coluna']] = strtolower($l['tipo']);
        if ($l['chave'] === 'PRI') {
            $pks[$t][] = $l['coluna'];
        }
    }
    foreach ($esquema as $t => $def) {
        if (count($pks[$t]) === 1) {
            $esquema[$t]['pk'] = $pks[$t][0];
        } elseif (count($pks[$t]) === 0) {
            foreach (array_keys($def['colunas']) as $c) {
                if (strtolower($c) === 'id') {
                    $esquema[$t]['pk'] = $c;
                }
            }
        }
    }
    return $esquema;
}

function localizarEmpresa(PDO $pdo, array $esquema, $termo)
{
    $tabela = null;
    foreach (array_keys($esquema) as $t) {
        if (strtolower($t) === 'empresas') {
            $tabela = $t;
        }
    }
    if ($tabela === null || $esquema[$tabela]['pk'] === null) {
        falhar('tabela "empresas" (com chave primaria) nao encontrada no banco');
    }
    $pk = $esquema[$tabela]['pk'];
    $colsNome = array();
    foreach (array_keys($esquema[$tabela]['colunas']) as $c) {
        if (in_array(strtolower($c), array('nome_fantasia', 'razao_social', 'nome', 'fantasia', 'cnpj', 'cidade'), true)) {
            $colsNome[] = $c;
        }
    }
    $mostrar = implode(', ', array_map('q', array_merge(array($pk), $colsNome)));

    if (ctype_digit($termo)) {
        $st = $pdo->prepare("SELECT $mostrar FROM " . q($tabela) . ' WHERE ' . q($pk) . ' = ?');
        $st->execute(array($termo));
    } else {
        if (!$colsNome) {
            falhar('a tabela empresas nao tem coluna de nome; informe o id');
        }
        $like = '%' . preg_replace('/\s+/', '%', $termo) . '%';
        $ou = array();
        $args = array();
        foreach ($colsNome as $c) {
            $ou[] = q($c) . ' LIKE ?';
            $args[] = $like;
        }
        $st = $pdo->prepare("SELECT $mostrar FROM " . q($tabela) . ' WHERE ' . implode(' OR ', $ou) . ' ORDER BY ' . q($pk));
        $st->execute($args);
    }
    $achadas = $st->fetchAll();
    if (count($achadas) === 0) {
        falhar("nenhuma empresa encontrada para \"$termo\"", 2);
    }
    if (count($achadas) > 1) {
        fwrite(STDERR, "Mais de uma empresa combina com \"$termo\". Rode de novo com o id:\n");
        foreach ($achadas as $e) {
            fwrite(STDERR, '  ' . implode(' | ', array_map('normalizar', $e)) . "\n");
        }
        exit(2);
    }
    $e = $achadas[0];
    $nome = '';
    foreach (array('nome_fantasia', 'fantasia', 'nome', 'razao_social') as $preferida) {
        foreach ($colsNome as $c) {
            if ($nome === '' && strtolower($c) === $preferida && trim((string) $e[$c]) !== '') {
                $nome = normalizar($e[$c]);
            }
        }
    }
    return array('tabela' => $tabela, 'pk' => $pk, 'id' => $e[$pk], 'nome' => $nome, 'linha' => $e);
}

// ---------------------------------------------------------------- plano

function plurais($s)
{
    $r = array($s, $s . 's', $s . 'es');
    if (substr($s, -2) === 'ao') {
        $r[] = substr($s, 0, -2) . 'oes';
    }
    if (substr($s, -1) === 'l') {
        $r[] = substr($s, 0, -1) . 'is';
    }
    if (substr($s, -1) === 'm') {
        $r[] = substr($s, 0, -1) . 'ns';
    }
    return $r;
}

/** Nomes de tabela para os quais uma coluna id_xxx pode apontar, do mais especifico ao mais generico. */
function candidatosPai($coluna, $soNomeCompleto = false)
{
    $c = strtolower($coluna);
    if (preg_match('/^id_(.+)$/', $c, $m) || preg_match('/^(.+)_id$/', $c, $m) || preg_match('/^id([a-z].+)$/', $c, $m)) {
        $partes = explode('_', $m[1]);
    } else {
        return array();
    }
    $out = array();
    for ($n = count($partes); $n >= ($soNomeCompleto ? count($partes) : 1); $n--) {
        $base = implode('_', array_slice($partes, 0, $n));
        foreach (plurais($base) as $p) {
            $out[] = $p;
        }
        if ($n > 1) {
            $resto = '_' . implode('_', array_slice($partes, 1, $n - 1));
            foreach (plurais($partes[0]) as $p) {
                $out[] = $p . $resto;
                foreach (plurais(substr($resto, 1)) as $pr) {
                    $out[] = $p . '_' . $pr;
                }
            }
        }
    }
    return array_values(array_unique($out));
}

/**
 * Colunas id_xxx da tabela que apontam para tabelas ja incluidas no plano.
 * @return array array(ligacoes por tabela de negocio, ligacoes por usuario dono do registro)
 */
function ligacoesPossiveis($t, array $def, array $plano, array $esquema, array $porNome, array $empresa)
{
    $fortes = array();
    $fracas = array();
    foreach (array_keys($def['colunas']) as $c) {
        foreach (candidatosPai($c) as $cand) {
            if (!isset($porNome[$cand])) {
                continue;
            }
            $pai = $porNome[$cand];
            if ($pai === $t || !isset($plano[$pai]) || $esquema[$pai]['pk'] === null || $pai === $empresa['tabela']) {
                continue;
            }
            if (preg_match(REGEX_TABELA_USUARIO, $pai)) {
                // So o dono do registro (id_usuario); colunas de auditoria como
                // id_usuario_alteracao nao dizem de qual empresa e a linha.
                if (strtolower($c) === 'id_usuario') {
                    $fracas[] = array('coluna' => $c, 'pai' => $pai);
                }
            } else {
                $fortes[] = array('coluna' => $c, 'pai' => $pai);
            }
            break;
        }
    }
    return array($fortes, $fracas);
}

/**
 * @return array array('tabelas' => tabela => array('modo', 'coluna'|'ligacoes'), 'fora' => tabela => motivo, 'avisos' => array)
 */
function montarPlano(PDO $pdo, array $esquema, array $empresa, array $opts)
{
    $porNome = array();
    foreach (array_keys($esquema) as $t) {
        $porNome[strtolower($t)] = $t;
    }
    $plano = array();
    $fora = array();
    $avisos = array();

    $plano[$empresa['tabela']] = array('modo' => 'empresa', 'coluna' => $empresa['pk']);

    foreach ($esquema as $t => $def) {
        if (isset($plano[$t])) {
            continue;
        }
        if (in_array(strtolower($t), $opts['excluir'], true)) {
            $fora[$t] = 'excluida por opcao';
            continue;
        }
        if (!$opts['incluir-backups'] && preg_match(REGEX_TABELA_BACKUP, $t)) {
            $fora[$t] = 'nome de backup (use --incluir-backups para incluir)';
            continue;
        }
        foreach (array_keys($def['colunas']) as $c) {
            if (preg_match(REGEX_COLUNA_EMPRESA, $c)) {
                $plano[$t] = array('modo' => 'direto', 'coluna' => $c);
            } elseif (preg_match(REGEX_COLUNA_ID_EMPRESA, $c)) {
                $avisos[] = "$t.$c menciona empresa mas nao foi usada como filtro";
            }
        }
    }

    // Tabelas filhas, nivel a nivel, ate nao achar mais nenhuma.
    do {
        $novas = array();
        foreach ($esquema as $t => $def) {
            if (isset($plano[$t]) || isset($fora[$t])) {
                continue;
            }
            list($fortes, $fracas) = ligacoesPossiveis($t, $def, $plano, $esquema, $porNome, $empresa);
            if ($fortes || $fracas) {
                $novas[$t] = array('modo' => 'filho', 'ligacoes' => array_merge($fortes, $fracas));
            }
        }
        $plano = $plano + $novas;
    } while ($novas);

    // Segunda passada: uma filha tambem pode se ligar a outra filha achada no mesmo nivel
    // ou depois (ex.: fluxo_loja.id_vendedor -> vendedores), desde que nao feche um ciclo.
    $depende = function ($a, $b) use (&$depende, &$plano) {
        if ($a === $b) {
            return true;
        }
        if ($plano[$a]['modo'] !== 'filho') {
            return false;
        }
        foreach ($plano[$a]['ligacoes'] as $l) {
            if ($depende($l['pai'], $b)) {
                return true;
            }
        }
        return false;
    };
    foreach (array_keys($plano) as $t) {
        if ($plano[$t]['modo'] !== 'filho') {
            continue;
        }
        list($fortes, $fracas) = ligacoesPossiveis($t, $esquema[$t], $plano, $esquema, $porNome, $empresa);
        $aceitas = array();
        foreach (array_merge($fortes, $fracas) as $l) {
            if (!$depende($l['pai'], $t)) {
                $aceitas[] = $l;
            }
        }
        if ($aceitas) {
            $plano[$t]['ligacoes'] = $aceitas;
        }
    }

    // Ordena para que todo pai seja exportado antes das filhas.
    $ordenado = array();
    $visitar = function ($t) use (&$visitar, &$ordenado, &$plano) {
        if (isset($ordenado[$t])) {
            return;
        }
        if ($plano[$t]['modo'] === 'filho') {
            foreach ($plano[$t]['ligacoes'] as $l) {
                $visitar($l['pai']);
            }
        }
        $ordenado[$t] = $plano[$t];
    };
    foreach (array_keys($plano) as $t) {
        $visitar($t);
    }
    $plano = $ordenado;

    // Tabelas "mistas": tem id_empresa, mas tambem linhas globais (id_empresa nulo ou 0)
    // que qualquer empresa usa, como os modelos da FIPE em modelos_11.
    $mistas = array();
    foreach ($plano as $t => $item) {
        if ($item['modo'] === 'direto' && $esquema[$t]['pk'] !== null) {
            $c = q($item['coluna']);
            if ($pdo->query('SELECT 1 FROM ' . q($t) . " WHERE $c IS NULL OR $c = 0 LIMIT 1")->fetchAll()) {
                $mistas[$t] = $item['coluna'];
            }
        }
    }

    // Referencias a tabelas de apoio: coluna de uma tabela exportada -> tabela global ou mista.
    $refs = array();
    foreach ($plano as $t => $item) {
        foreach (array_keys($esquema[$t]['colunas']) as $c) {
            $cands = candidatosPai($c, true);
            foreach (array(strtolower("$t.$c"), strtolower($c)) as $chave) {
                if (isset(APELIDOS_APOIO[$chave])) {
                    $cands = array(APELIDOS_APOIO[$chave]);
                    break;
                }
            }
            foreach ($cands as $cand) {
                if (!isset($porNome[$cand])) {
                    continue;
                }
                $alvo = $porNome[$cand];
                $motivoFora = isset($fora[$alvo]) ? $fora[$alvo] : '';
                if ($alvo === $t || $esquema[$alvo]['pk'] === null || $alvo === $empresa['tabela']
                    || preg_match(REGEX_TABELA_USUARIO, $alvo)
                    || strpos($motivoFora, 'excluida') === 0 || strpos($motivoFora, 'nome de backup') === 0
                    || (isset($plano[$alvo]) && !isset($mistas[$alvo]))) {
                    continue;
                }
                $refs[$t][$c] = $alvo;
                break;
            }
        }
    }

    foreach ($esquema as $t => $def) {
        if (!isset($plano[$t]) && !isset($fora[$t])) {
            $fora[$t] = 'sem vinculo com empresa (tabela global)';
        }
    }
    foreach ($refs as $cols) {
        foreach ($cols as $alvo) {
            unset($fora[$alvo]);
        }
    }
    ksort($fora);
    return array('tabelas' => $plano, 'fora' => $fora, 'avisos' => $avisos, 'mistas' => $mistas, 'refs' => $refs);
}

function descreverFiltro($tabela, array $item)
{
    if ($item['modo'] === 'filho') {
        $partes = array();
        foreach ($item['ligacoes'] as $l) {
            $partes[] = $l['coluna'] . ' -> ' . $l['pai'];
        }
        return 'via ' . implode(' ou ', $partes);
    }
    return $item['coluna'] . ' = empresa';
}

// ---------------------------------------------------------------- saida

function normalizar($v)
{
    if ($v === null) {
        return '';
    }
    $v = (string) $v;
    if ($v !== '' && !preg_match('//u', $v)) {
        $v = function_exists('mb_convert_encoding')
            ? mb_convert_encoding($v, 'UTF-8', 'Windows-1252')
            : utf8_encode($v);
    }
    return $v;
}

function slug($s)
{
    if (function_exists('iconv')) {
        $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
        if ($t !== false && $t !== '') {
            $s = $t;
        }
    }
    $s = strtolower(trim(preg_replace('/[^A-Za-z0-9]+/', '-', $s), '-'));
    return $s === '' ? 'empresa' : substr($s, 0, 40);
}

/** Gravador minimo de .xlsx (uma aba por tabela), em streaming, sem bibliotecas. */
class Planilha
{
    private $tmp;
    private $abas = array();
    private $fh = null;
    private $atual = null;
    private $seq = 0;

    public function __construct($tmp)
    {
        $this->tmp = $tmp;
        if (!is_dir($tmp)) {
            mkdir($tmp, 0700, true);
        }
    }

    private function nomeAba($nome)
    {
        $base = substr(preg_replace('/[\[\]:*?\/\\\\]/', '_', $nome), 0, 31);
        $final = $base;
        $n = 2;
        $usados = array();
        foreach ($this->abas as $a) {
            $usados[strtolower($a['nome'])] = true;
        }
        while (isset($usados[strtolower($final)])) {
            $suf = '_' . $n++;
            $final = substr($base, 0, 31 - strlen($suf)) . $suf;
        }
        return $final;
    }

    private static function texto($v)
    {
        $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $v);
        if (function_exists('mb_substr') && strlen($v) > LIMITE_CELULA_EXCEL) {
            $v = mb_substr($v, 0, LIMITE_CELULA_EXCEL - 20, 'UTF-8') . ' [...cortado]';
        }
        return htmlspecialchars($v, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8');
    }

    public function abrirAba($nome, array $cabecalho, $primeira = false)
    {
        $this->seq++;
        $arquivo = $this->tmp . '/sheet' . $this->seq . '.xml';
        $this->atual = array('nome' => $this->nomeAba($nome), 'arquivo' => $arquivo, 'seq' => $this->seq, 'linhas' => 0, 'cortada' => false, 'primeira' => $primeira);
        $this->fh = fopen($arquivo, 'wb');
        fwrite($this->fh, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            . '<sheetData>');
        $this->linha($cabecalho, array(), true);
    }

    /** @param array $numericas indices (0-based) das colunas a gravar como numero */
    public function linha(array $valores, array $numericas = array(), $negrito = false)
    {
        if ($this->atual['linhas'] >= LIMITE_LINHAS_EXCEL) {
            $this->atual['cortada'] = true;
            return;
        }
        $this->atual['linhas']++;
        $xml = '<row r="' . $this->atual['linhas'] . '">';
        $i = 0;
        foreach ($valores as $v) {
            if ($v === '' || $v === null) {
                $xml .= '<c/>';
            } elseif (isset($numericas[$i]) && preg_match('/^-?\d{1,15}(\.\d+)?$/', $v)) {
                $xml .= '<c><v>' . $v . '</v></c>';
            } else {
                $xml .= '<c t="inlineStr"' . ($negrito ? ' s="1"' : '') . '><is><t xml:space="preserve">' . self::texto($v) . '</t></is></c>';
            }
            $i++;
        }
        fwrite($this->fh, $xml . '</row>');
    }

    public function fecharAba($descartar = false)
    {
        fwrite($this->fh, '</sheetData></worksheet>');
        fclose($this->fh);
        $this->fh = null;
        $cortada = $this->atual['cortada'];
        if ($descartar) {
            unlink($this->atual['arquivo']);
        } elseif ($this->atual['primeira']) {
            array_unshift($this->abas, $this->atual);
        } else {
            $this->abas[] = $this->atual;
        }
        $this->atual = null;
        return $cortada;
    }

    public function salvar($destino)
    {
        $ns = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        $rel = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $pkg = 'http://schemas.openxmlformats.org/package/2006';
        $ct = 'application/vnd.openxmlformats-officedocument.spreadsheetml';
        $cab = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';

        $tipos = '';
        $sheets = '';
        $rels = '';
        $n = 0;
        foreach ($this->abas as $a) {
            $n++;
            $tipos .= '<Override PartName="/xl/worksheets/sheet' . $a['seq'] . '.xml" ContentType="' . $ct . '.worksheet+xml"/>';
            $sheets .= '<sheet name="' . htmlspecialchars($a['nome'], ENT_QUOTES | ENT_XML1, 'UTF-8') . '" sheetId="' . $n . '" r:id="rId' . $n . '"/>';
            $rels .= '<Relationship Id="rId' . $n . '" Type="' . $rel . '/worksheet" Target="worksheets/sheet' . $a['seq'] . '.xml"/>';
        }
        $rels .= '<Relationship Id="rId' . ($n + 1) . '" Type="' . $rel . '/styles" Target="styles.xml"/>';

        $zip = new ZipArchive();
        if ($zip->open($destino, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("nao consegui criar $destino");
        }
        $zip->addFromString('[Content_Types].xml', $cab . '<Types xmlns="' . $pkg . '/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="' . $ct . '.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="' . $ct . '.styles+xml"/>'
            . $tipos . '</Types>');
        $zip->addFromString('_rels/.rels', $cab . '<Relationships xmlns="' . $pkg . '/relationships">'
            . '<Relationship Id="rId1" Type="' . $rel . '/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', $cab . '<workbook xmlns="' . $ns . '" xmlns:r="' . $rel . '"><sheets>' . $sheets . '</sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', $cab . '<Relationships xmlns="' . $pkg . '/relationships">' . $rels . '</Relationships>');
        $zip->addFromString('xl/styles.xml', $cab . '<styleSheet xmlns="' . $ns . '">'
            . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
            . '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
            . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/></cellXfs>'
            . '</styleSheet>');
        foreach ($this->abas as $a) {
            $zip->addFile($a['arquivo'], 'xl/worksheets/sheet' . $a['seq'] . '.xml');
        }
        $zip->close();
        $this->limpar();
    }

    public function limpar()
    {
        foreach (glob($this->tmp . '/sheet*.xml') as $f) {
            unlink($f);
        }
        @rmdir($this->tmp);
    }
}

/**
 * Executa as consultas e grava as linhas no CSV da tabela (criando ou anexando).
 * $idsSaida (se nao nulo) recebe as chaves gravadas; linhas cuja chave ja esta la sao puladas.
 * $referidos[alvo][id] recebe os valores das colunas de $refs (referencias a tabelas de apoio).
 * @return array array('linhas' => int, 'omitidas' => array)
 */
function gravarConsultas(PDO $pdo, array $def, array $consultas, $arquivoCsv, $anexar, &$idsSaida, array $refs, array &$referidos)
{
    $pk = $def['pk'];
    $colunas = array();
    $omitidas = array();
    $binarias = array();
    foreach ($def['colunas'] as $c => $tipo) {
        if (preg_match(REGEX_COLUNA_SENSIVEL, $c)) {
            $omitidas[] = $c;
            continue;
        }
        $colunas[] = $c;
        if (strpos($tipo, 'blob') !== false || strpos($tipo, 'binary') !== false) {
            $binarias[$c] = true;
        }
    }

    $csv = fopen($arquivoCsv, $anexar ? 'ab' : 'wb');
    if (!$anexar) {
        fwrite($csv, "\xEF\xBB\xBF");
        fputcsv($csv, $colunas, ';', '"', '');
    }

    $semPk = array();
    $total = 0;
    $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
    foreach ($consultas as $consulta) {
        $st = $pdo->prepare($consulta[0]);
        $st->execute($consulta[1]);
        while ($linha = $st->fetch()) {
            if ($idsSaida !== null) {
                if ($pk !== null && $linha[$pk] !== null) {
                    if (isset($idsSaida[$linha[$pk]])) {
                        continue;
                    }
                    $idsSaida[$linha[$pk]] = true;
                } elseif (count($consultas) > 1) {
                    $chave = md5(serialize($linha));
                    if (isset($semPk[$chave])) {
                        continue;
                    }
                    $semPk[$chave] = true;
                }
            }
            foreach ($refs as $c => $alvo) {
                if ($linha[$c] !== null && $linha[$c] !== '' && $linha[$c] !== '0') {
                    $referidos[$alvo][$linha[$c]] = true;
                }
            }
            $valores = array();
            foreach ($colunas as $c) {
                $v = $linha[$c];
                if (isset($binarias[$c]) && $v !== null && $v !== '') {
                    $v = '[binario ' . strlen($v) . ' bytes]';
                }
                $valores[] = normalizar($v);
            }
            fputcsv($csv, $valores, ';', '"', '');
            $total++;
        }
        $st->closeCursor();
    }
    $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
    fclose($csv);
    return array('linhas' => $total, 'omitidas' => $omitidas);
}

/** Consultas "coluna IN (ids)" em lotes. */
function consultasPorIds(PDO $pdo, $tabela, $coluna, array $idsLista, $extra = '')
{
    $consultas = array();
    foreach (array_chunk($idsLista, TAMANHO_LOTE_IDS) as $lote) {
        $consultas[] = array(
            'SELECT * FROM ' . q($tabela) . ' WHERE ' . q($coluna) . ' IN (' . implode(',', array_map(array($pdo, 'quote'), $lote)) . ')' . $extra,
            array(),
        );
    }
    return $consultas;
}

/** Copia um CSV gerado para uma aba da planilha. Devolve true se a aba foi cortada. */
function csvParaAba(Planilha $planilha, $arquivoCsv, $nomeAba, array $tiposColunas)
{
    $fh = fopen($arquivoCsv, 'rb');
    fread($fh, 3); // BOM
    $cabecalho = fgetcsv($fh, 0, ';', '"', '');
    $numericas = array();
    foreach ($cabecalho as $i => $c) {
        $tipo = isset($tiposColunas[$c]) ? $tiposColunas[$c] : '';
        if (in_array($tipo, array('tinyint', 'smallint', 'mediumint', 'int', 'bigint', 'decimal', 'float', 'double'), true)) {
            $numericas[$i] = true;
        }
    }
    $planilha->abrirAba($nomeAba, $cabecalho);
    while (($linha = fgetcsv($fh, 0, ';', '"', '')) !== false) {
        if ($linha !== array(null)) {
            $planilha->linha($linha, $numericas);
        }
    }
    fclose($fh);
    return $planilha->fecharAba();
}

function compactarPasta($pasta, $destinoZip)
{
    $zip = new ZipArchive();
    if ($zip->open($destinoZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        return false;
    }
    $raiz = basename($pasta);
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($pasta, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $arq) {
        $rel = str_replace('\\', '/', substr($arq->getPathname(), strlen($pasta) + 1));
        $zip->addFile($arq->getPathname(), $raiz . '/' . $rel);
    }
    return $zip->close();
}

// ---------------------------------------------------------------- principal

$opts = lerArgumentos($argv);
$pdo = conectar(lerConfigBanco($opts['ini'], $opts['env']));
$esquema = carregarEsquema($pdo);
$empresa = localizarEmpresa($pdo, $esquema, $opts['empresa']);
$plano = montarPlano($pdo, $esquema, $empresa, $opts);

info('Empresa: ' . implode(' | ', array_filter(array_map('normalizar', $empresa['linha']), 'strlen')));

// alvo => lista "tabela.coluna" que o referencia
$apoio = array();
foreach ($plano['refs'] as $t => $cols) {
    foreach ($cols as $c => $alvo) {
        $apoio[$alvo][] = "$t.$c";
    }
}

if ($opts['listar']) {
    info("\nTabelas que serao exportadas:");
    foreach ($plano['tabelas'] as $t => $item) {
        info(sprintf('  %-36s %s', $t, descreverFiltro($t, $item)));
    }
    info("\nTabelas de apoio (so as linhas referenciadas):");
    foreach ($apoio as $alvo => $origens) {
        info(sprintf('  %-36s %s', $alvo, (isset($plano['mistas'][$alvo]) ? 'linhas globais, ' : '') . 'referida por ' . implode(', ', $origens)));
    }
    info("\nTabelas que ficam de fora:");
    foreach ($plano['fora'] as $t => $motivo) {
        $chaves = preg_grep('/^id.|_id$|^cod|empresa|usuario|loja/i', array_keys($esquema[$t]['colunas']));
        info(sprintf('  %-36s %s%s', $t, $motivo, $chaves ? '  {' . implode(', ', $chaves) . '}' : ''));
    }
    if ($plano['avisos']) {
        info("\nAvisos:");
        foreach ($plano['avisos'] as $a) {
            info('  ' . $a);
        }
    }
    exit(0);
}

$temZip = class_exists('ZipArchive');
$nomePasta = 'export-empresa-' . $empresa['id'] . '-' . slug($empresa['nome']) . '-' . date('Ymd-His');
$saida = rtrim($opts['saida'] !== null ? $opts['saida'] : sys_get_temp_dir(), '/\\');
$pasta = $saida . '/' . $nomePasta;
$dirCsv = $pasta . '/csv';
if (!@mkdir($dirCsv, 0700, true)) {
    falhar("nao consegui criar a pasta $dirCsv");
}

// Fase 1: tabelas da empresa, pais antes das filhas.
$ids = array();        // tabela => chaves ja gravadas
$referidos = array();  // tabela de apoio => ids referenciados
$resultado = array();  // tabela => array(linhas, omitidas, filtro, apoio, cortada)
foreach ($plano['tabelas'] as $t => $item) {
    if ($item['modo'] === 'filho') {
        $consultas = array();
        foreach ($item['ligacoes'] as $l) {
            $idsPai = isset($ids[$l['pai']]) ? array_keys($ids[$l['pai']]) : array();
            $consultas = array_merge($consultas, consultasPorIds($pdo, $t, $l['coluna'], $idsPai));
        }
    } else {
        $consultas = array(array('SELECT * FROM ' . q($t) . ' WHERE ' . q($item['coluna']) . ' = ?', array($empresa['id'])));
    }
    $ids[$t] = array();
    $refs = isset($plano['refs'][$t]) ? $plano['refs'][$t] : array();
    $r = gravarConsultas($pdo, $esquema[$t], $consultas, "$dirCsv/$t.csv", false, $ids[$t], $refs, $referidos);
    $resultado[$t] = $r + array('filtro' => descreverFiltro($t, $item), 'apoio' => 0, 'cortada' => false);
    info(sprintf('  %-36s %8d linhas', $t, $r['linhas']));
}

// Fase 2: tabelas de apoio, so com as linhas referenciadas (e ainda nao gravadas).
foreach ($apoio as $alvo => $origens) {
    $mista = isset($plano['mistas'][$alvo]);
    if (!isset($ids[$alvo])) {
        $ids[$alvo] = array();
    }
    $faltam = array_keys(array_diff_key(isset($referidos[$alvo]) ? $referidos[$alvo] : array(), $ids[$alvo]));
    $extra = '';
    if ($mista) {
        $c = q($plano['mistas'][$alvo]);
        $extra = " AND ($c IS NULL OR $c = 0)";
    }
    $consultas = consultasPorIds($pdo, $alvo, $esquema[$alvo]['pk'], $faltam, $extra);
    $nada = array();
    $r = gravarConsultas($pdo, $esquema[$alvo], $consultas, "$dirCsv/$alvo.csv", $mista, $ids[$alvo], array(), $nada);
    if ($mista) {
        $resultado[$alvo]['linhas'] += $r['linhas'];
        $resultado[$alvo]['apoio'] = $r['linhas'];
    } else {
        $resultado[$alvo] = $r + array('filtro' => 'apoio: linhas referidas por ' . implode(', ', $origens), 'apoio' => $r['linhas'], 'cortada' => false);
    }
    info(sprintf('  %-36s %8d linhas de apoio', $alvo, $r['linhas']));
}

foreach ($resultado as $t => $r) {
    if ($r['linhas'] === 0) {
        unlink("$dirCsv/$t.csv");
    }
}

// Planilha: uma aba por CSV.
if ($temZip) {
    $planilha = new Planilha($pasta . '/.xlsx-tmp');
    foreach ($resultado as $t => $r) {
        if ($r['linhas'] > 0) {
            $resultado[$t]['cortada'] = csvParaAba($planilha, "$dirCsv/$t.csv", $t, $esquema[$t]['colunas']);
        }
    }
}

// RESUMO
$linhasResumo = array();
$linhasResumo[] = 'Exportacao de dados - empresa ' . $empresa['id'] . ' - ' . $empresa['nome'];
$linhasResumo[] = 'Gerado em ' . date('d/m/Y H:i:s');
$linhasResumo[] = '';
$linhasResumo[] = 'TABELAS EXPORTADAS (linhas / filtro)';
$totalGeral = 0;
foreach ($resultado as $t => $r) {
    if ($r['linhas'] === 0) {
        continue;
    }
    $totalGeral += $r['linhas'];
    $obs = '';
    if ($r['apoio'] > 0 && isset($plano['mistas'][$t])) {
        $obs .= '  [inclui ' . $r['apoio'] . ' linhas globais referidas pelos dados da empresa]';
    }
    if ($r['omitidas']) {
        $obs .= '  [colunas omitidas: ' . implode(', ', $r['omitidas']) . ']';
    }
    if ($r['cortada']) {
        $obs .= '  [aba do Excel cortada no limite de linhas; o CSV esta completo]';
    }
    $linhasResumo[] = sprintf('  %-36s %8d  %s%s', $t, $r['linhas'], $r['filtro'], $obs);
}
$linhasResumo[] = sprintf('  %-36s %8d', 'TOTAL', $totalGeral);
$linhasResumo[] = '';
$linhasResumo[] = 'TABELAS DA EMPRESA SEM NENHUM REGISTRO';
foreach ($resultado as $t => $r) {
    if ($r['linhas'] === 0) {
        $linhasResumo[] = '  ' . $t;
    }
}
$linhasResumo[] = '';
$linhasResumo[] = 'TABELAS NAO EXPORTADAS (motivo)';
foreach ($plano['fora'] as $t => $motivo) {
    $linhasResumo[] = sprintf('  %-36s %s', $t, $motivo);
}
if ($plano['avisos']) {
    $linhasResumo[] = '';
    $linhasResumo[] = 'AVISOS';
    foreach ($plano['avisos'] as $a) {
        $linhasResumo[] = '  ' . $a;
    }
}
file_put_contents($pasta . '/RESUMO.txt', "\xEF\xBB\xBF" . implode("\r\n", $linhasResumo) . "\r\n");

$arquivoFinal = $pasta;
if ($temZip) {
    $planilha->abrirAba('RESUMO', array('Tabela', 'Linhas', 'Filtro'), true);
    foreach ($resultado as $t => $r) {
        if ($r['linhas'] > 0) {
            $planilha->linha(array($t, (string) $r['linhas'], $r['filtro']), array(1 => true));
        }
    }
    $planilha->fecharAba();
    $planilha->salvar($pasta . '/' . slug($empresa['nome']) . '.xlsx');
    $zipFinal = $saida . '/' . $nomePasta . '.zip';
    if (compactarPasta($pasta, $zipFinal)) {
        $arquivoFinal = $zipFinal;
    }
} else {
    info('Aviso: extensao zip do PHP ausente; gerados apenas os CSVs (sem .xlsx e sem .zip).');
}

info('');
info('Total: ' . $totalGeral . ' linhas em ' . count(array_filter($resultado, function ($r) {
    return $r['linhas'] > 0;
})) . ' tabelas.');
info('PASTA=' . $pasta);
info('ARQUIVO=' . $arquivoFinal);
