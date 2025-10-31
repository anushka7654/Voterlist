<?php
// get_full_voter_data.php
// GET API that returns ALL table columns with optional filters and pagination
// Params: search_field=(epic_id|name|mobile_number) & query=... & limit & offset & order_by & sort

header('Content-Type: application/json; charset=UTF-8');
require_once __DIR__ . '/db_connect.php';

function out($code, $payload) { http_response_code($code); echo json_encode($payload, JSON_UNESCAPED_UNICODE); exit; }

$limitParam = $_GET['limit'] ?? null;
if ($limitParam === null || strtolower((string)$limitParam) === 'all' || (int)$limitParam === 0) {
  $limit = null; // no limit
} else {
  $limit = max(1, min(100000, (int)$limitParam));
}
$offset   = isset($_GET['offset']) ? max(0, (int)$_GET['offset']) : 0;
$order_by = isset($_GET['order_by']) ? trim((string)$_GET['order_by']) : '';
$sort     = isset($_GET['sort']) && strtoupper($_GET['sort']) === 'DESC' ? 'DESC' : 'ASC';
$search_field = isset($_GET['search_field']) ? strtolower(trim((string)$_GET['search_field'])) : '';
$query_val    = isset($_GET['query']) ? trim((string)$_GET['query']) : '';
$action       = isset($_GET['action']) && strtolower($_GET['action']) === 'count' ? 'count' : 'list';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

// 1) Detect table
$table = null;
$candidates = ['voting_data_final_xls','voter_data_final_xls','Voting Data_Final','Voting_Data_Final'];
$stmt = $conn->prepare('SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1');
if ($stmt) {
  foreach ($candidates as $cand) {
    $stmt->bind_param('s', $cand);
    $stmt->execute(); $stmt->store_result();
    if ($stmt->num_rows > 0) { $table = $cand; break; }
  }
  $stmt->close();
}
if (!$table) {
  $lk = '%vot%final%';
  $f = $conn->prepare('SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) LIKE ? LIMIT 1');
  $f->bind_param('s', $lk); $f->execute(); $r = $f->get_result();
  if ($row = $r->fetch_assoc()) { $table = $row['TABLE_NAME']; }
  $f->close();
}
if (!$table) out(500, ['status'=>'error','message'=>'Could not detect table']);

// 2) Fetch all columns
$actual_cols = [];
$colStmt = $conn->prepare('SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION');
$colStmt->bind_param('s', $table); $colStmt->execute(); $cres = $colStmt->get_result();
while ($cr = $cres->fetch_assoc()) { $actual_cols[] = $cr['COLUMN_NAME']; }
$colStmt->close();
if (!$actual_cols) out(500, ['status'=>'error','message'=>'No columns found for table']);

$select = implode(', ', array_map(fn($c)=>'`'.$c.'`', $actual_cols));

// 3) Build WHERE based on known patterns
$where = [];$types='';$vals=[];
if ($search_field && $query_val !== '') {
  if ($search_field === 'epic_id' || $search_field === 'voter_id') {
    // try common EPIC columns by number order: COL 7 / 8 / 10 or any containing EPIC
    $epicCols = array_values(array_filter($actual_cols, fn($c)=> in_array(strtoupper($c), ['COL 7','COL 8','COL 10']) || stripos($c, 'epic')!==false || stripos($c,'voter')!==false));
    if (!$epicCols && in_array('COL 7', $actual_cols, true)) { $epicCols=['COL 7']; }
    if (!$epicCols) { out(400, ['status'=>'error','message'=>'EPIC column not found']); }
    // use first match
    $col = $epicCols[0];
    $where[] = 'UPPER(`'.$col.'`) = UPPER(?)'; $types.='s'; $vals[] = $query_val; if ($limit !== null) { $limit = min($limit, 1); }
  } elseif ($search_field === 'name') {
    // Prefer Marathi name COL 3; else any column with 'name'
    $nameCol = in_array('COL 3', $actual_cols, true) ? 'COL 3' : (array_values(array_filter($actual_cols, fn($c)=> stripos($c,'name')!==false))[0] ?? null);
    if (!$nameCol) out(400, ['status'=>'error','message'=>'Name column not found']);
    $where[] = '`'.$nameCol.'` LIKE ?'; $types.='s'; $vals[] = '%'.$query_val.'%';
  } elseif ($search_field === 'mobile_number') {
    // Prefer COL 9; else any column with phone/mobile
    $mobCol = in_array('COL 9', $actual_cols, true) ? 'COL 9' : (array_values(array_filter($actual_cols, fn($c)=> stripos($c,'mob')!==false || stripos($c,'phone')!==false || stripos($c,'tel')!==false))[0] ?? null);
    if (!$mobCol) out(400, ['status'=>'error','message'=>'Mobile column not found']);
    $where[] = '`'.$mobCol.'` = ?'; $types.='s'; $vals[] = $query_val; if ($limit !== null) { $limit = min($limit, 50); }
  } else {
    out(400, ['status'=>'error','message'=>'Invalid search_field. Use epic_id | name | mobile_number']);
  }
}

if ($action === 'count') {
  $sql = 'SELECT COUNT(*) AS total FROM `'.$table.'`';
  if ($where) { $sql .= ' WHERE '.implode(' AND ', $where); }
  $q = $conn->prepare($sql);
  if ($types !== '') { $q->bind_param($types, ...$vals); }
  $q->execute();
  $res = $q->get_result();
  $row = $res->fetch_assoc();
  $q->close();
  out(200, ['status'=>'success','total'=>(int)($row['total'] ?? 0)]);
}

$sql = 'SELECT '.$select.' FROM `'.$table.'`';
if ($where) { $sql .= ' WHERE '.implode(' AND ', $where); }
// secure order_by
if ($order_by && in_array($order_by, $actual_cols, true)) { $sql .= ' ORDER BY `'.$order_by.'` '.$sort; }
if ($limit !== null) { $sql .= ' LIMIT '.(int)$limit.' OFFSET '.(int)$offset; }

$q = $conn->prepare($sql);
if ($types !== '') { $q->bind_param($types, ...$vals); }
$q->execute();
$res = $q->get_result();
$data = [];
while ($row = $res->fetch_assoc()) { $data[] = $row; }
$q->close();

out(200, ['status'=>'success','total'=>count($data),'columns'=>$actual_cols,'data'=>$data]);
