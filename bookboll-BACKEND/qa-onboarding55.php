<?php
declare(strict_types=1);

// One specific disposable preview run. Install OUTSIDE the web root and remove after use.
// No application bootstrap, filesystem writes, external services, or broad cleanup mode.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
ini_set('display_errors', '0');
ini_set('log_errors', '0');

const OWNER_ID = 53851;
const BUSINESS_ID = 8686;
const NORTH_ID = 7527;
const SOUTH_ID = 7528;
const COURT_ID = 1286;
const PASS_ID = 7263;
const COURT_NEW = 'Alto Centre Court ap7m2';
const PASS_NEW = 'Alto Plus ap7m2';

const OWNER_EMAIL = 'bb-review-55-ap7m2@example.test';
const OWNER_NAME = 'QA Alto Owner';
const SITE_SLUG = 'bb-review-55-ap7m2';
const BUSINESS_NAME = 'QA Alto Sports ap7m2';
const NORTH_NAME = 'Alto North ap7m2';
const SOUTH_NAME = 'Alto South ap7m2';
const COURT_NAME = 'Alto Court ap7m2';
const PASS_NAME = 'Alto Pass ap7m2';
const USER_MODEL = 'App\Models\User';
const ALERT_MODEL = 'App\Notifications\AdminAlert';

final class QaGuard extends RuntimeException {}
function check55(bool $ok, string $reason): void {
    if (!$ok) throw new QaGuard($reason);
}
function report55(string $result, array $details = []): void {
    fwrite(STDOUT, 'QA_ONBOARDING_55 '.json_encode(['result'=>$result] + $details).PHP_EOL);
}

$stage = 'environment';
$db = null;
$committed = false;
try {
    foreach ([
        'RAILWAY_PROJECT_ID'=>'b06ae313-6155-4840-8d56-eb85b129dea3',
        'RAILWAY_ENVIRONMENT_ID'=>'4e93ebf7-420e-4390-8c47-51cf198e98dd',
        'RAILWAY_SERVICE_ID'=>'45ae9d65-41a7-4694-b2ad-4b3b5be119a7',
        'DB_HOST'=>'payments-db.railway.internal',
        'DB_DATABASE'=>'bookboll_preview',
    ] as $key=>$expected) check55(getenv($key) === $expected, 'mismatch_'.$key);
    foreach (['PAYMENTS_PREVIEW','BOOKBOLL_WORKSPACE'] as $key) {
        check55(in_array(getenv($key), ['true','1'], true), 'disabled_'.$key);
    }
    check55(in_array(getenv('DB_PORT'), [false,'','3306'], true), 'mismatch_DB_PORT');
    check55(in_array(getenv('DB_CONNECTION'), [false,'','mysql'], true), 'mismatch_DB_CONNECTION');
    foreach ([OWNER_ID,BUSINESS_ID,NORTH_ID,SOUTH_ID,COURT_ID,PASS_ID] as $id) {
        check55(is_int($id) && $id > 0, 'missing_numeric_id');
    }
    check55(NORTH_ID !== SOUTH_ID, 'duplicate_venue_id');

    $stage = 'private_mysql';
    $db = new PDO('mysql:host=payments-db.railway.internal;port=3306;dbname=bookboll_preview;charset=utf8mb4',
        (string)getenv('DB_USERNAME'), (string)getenv('DB_PASSWORD'), [
            PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES=>false,
            PDO::ATTR_TIMEOUT=>5, PDO::MYSQL_ATTR_MULTI_STATEMENTS=>false,
        ]);
    $query = static function(string $sql, array $args = []) use ($db): PDOStatement {
        $statement = $db->prepare($sql);
        $statement->execute($args);
        return $statement;
    };
    $count = static fn(string $table, string $where, array $args): int =>
        (int)$query("SELECT COUNT(*) FROM `$table` WHERE ($where)", $args)->fetchColumn();
    $stage = 'marker';
    check55($query('SELECT DATABASE()')->fetchColumn()==='bookboll_preview', 'database_mismatch');
    check55((int)$query('SELECT @@FOREIGN_KEY_CHECKS')->fetchColumn()===1, 'foreign_keys_disabled');
    check55((int)$query('SELECT COUNT(*) FROM preview_import_marker WHERE completed_at IS NOT NULL')->fetchColumn()===1, 'preview_marker_invalid');
    $db->exec('SET SESSION innodb_lock_wait_timeout=4');
    $db->exec('SET SESSION lock_wait_timeout=5');

    $stage = 'schema';
    $engines = $query('SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchAll(PDO::FETCH_KEY_PAIR);
    $fks = $query("SELECT TABLE_NAME,COLUMN_NAME,REFERENCED_TABLE_NAME FROM information_schema.KEY_COLUMN_USAGE
        WHERE TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_SCHEMA=DATABASE() AND REFERENCED_COLUMN_NAME='id'
        AND REFERENCED_TABLE_NAME IN ('users','businesses','venues','listings','class_programs')")->fetchAll(PDO::FETCH_NUM);

    $u = OWNER_ID; $b = BUSINESS_ID; $n = NORTH_ID; $s = SOUTH_ID; $c = COURT_ID; $p = PASS_ID;
    $entities = [
        ['business',$b,BUSINESS_NAME], ['venue',$n,NORTH_NAME], ['venue',$s,SOUTH_NAME],
        ['listing',$c,COURT_NAME], ['program',$p,PASS_NAME],
    ];
    // Each tuple has the entire possible scope, then the only allowed subset and its cardinality.
    $roots = [
        'users'=>[
            'id=? OR email=? OR owner_user_id=?', [$u,OWNER_EMAIL,$u],
            'id=? AND BINARY email=? AND BINARY name=? AND workspace_access=1 AND owner_user_id IS NULL AND stripe_id IS NULL',
            [$u,OWNER_EMAIL,OWNER_NAME],1,1],
        'businesses'=>[
            'id=? OR username=? OR brand_subdomain=? OR owner_id=? OR legacy_owner_id=?', [$b,SITE_SLUG,SITE_SLUG,$u,$u],
            'id=? AND BINARY username=? AND BINARY brand_subdomain=? AND BINARY name=? AND owner_id=? AND legacy_owner_id=?
             AND status=? AND brand_enabled=1 AND brand_custom_domain IS NULL AND wallet_bank_profile IS NULL',
            [$b,SITE_SLUG,SITE_SLUG,BUSINESS_NAME,$u,$u,'active'],1,1],
        'venues'=>[
            'id IN (?,?) OR business_id=? OR owner_user_id=?', [$n,$s,$b,$u],
            'business_id=? AND owner_user_id=? AND approval_status=? AND ((id=? AND BINARY name=?) OR (id=? AND BINARY name=?))',
            [$b,$u,'approved',$n,NORTH_NAME,$s,SOUTH_NAME],2,2],
        'listings'=>[
            'id=? OR venue_id IN (?,?)',[$c,$n,$s],
            'id=? AND venue_id=? AND BINARY name=? AND approval_status=?',[$c,$n,COURT_NEW,'approved'],1,1],
        'class_programs'=>[
            'id=? OR venue_id IN (?,?) OR mapped_owner_user_id=? OR owner_user_id=?',[$p,$n,$s,$u,(string)$u],
            'id=? AND venue_id=? AND location_id=? AND owner_user_id=? AND mapped_owner_user_id=? AND BINARY name=? AND approval_status=? AND is_draft=0',
            [$p,$s,(string)$s,(string)$u,$u,PASS_NEW,'approved'],1,1],
    ];
    $children = [
        'business_memberships'=>[
            'business_id=? OR user_id=?',[$b,$u],
            'business_id=? AND user_id=? AND role=? AND status=? AND scope=? AND created_by=?',
            [$b,$u,'owner','active','all',$u],1,1],
        'policy_agreements'=>[
            'user_id=? OR business_id=?',[$u,$b],
            'user_id=? AND business_id=? AND subject_id=?',[$u,$b,$b],1,10],
        'user_venue'=>[
            'user_id=? OR venue_id IN (?,?)',[$u,$n,$s],
            'user_id=? AND venue_id IN (?,?)',[$u,$n,$s],2,2],
        'model_has_roles'=>[
            'model_type=? AND model_id=?',[USER_MODEL,$u],
            'model_type=? AND model_id=? AND role_id IN (SELECT id FROM roles WHERE name=?)',[USER_MODEL,$u,'provider_admin'],1,1],
        'provider_member_classes'=>[
            'program_id=?',[$p],
            'program_id=? AND created_by IN (?,?,?) AND from_listing=1 AND plan_id IS NULL AND BINARY name IN (?,?)',[$p,$u,53852,53853,PASS_NAME,PASS_NEW],0,50],
        'schedules'=>[
            'venue_id IN (?,?) OR listing_id=?',[$n,$s,$c],
            '((venue_id IN (?,?) AND listing_id IS NULL) OR (listing_id=? AND (venue_id IS NULL OR venue_id=?))) AND (created_by IS NULL OR created_by=?)',
            [$n,$s,$c,$n,$u],0,200],
        'pricing_groups'=>[
            'listing_id=?',[$c],
            'listing_id=? AND (created_by IS NULL OR created_by=?)',[$c,$u],0,50],
    ];
    foreach ([
        'personal_access_tokens'=>['tokenable_type=? AND tokenable_id=?',[USER_MODEL,$u]],
        'sessions'=>['user_id=?',[$u]],
    ] as $table=>[$where,$args]) $children[$table]=[$where,$args,$where,$args,0,30];

    $links=[]; $match=[]; $bellArgs=[]; $eventPairs=[]; $eventArgs=[];
    foreach ($entities as [$type,$id,$name]) {
        $link="/approvals?type=$type&review=$id";
        $links[]=$link;
        $match[]="(JSON_UNQUOTE(JSON_EXTRACT(data,'$.link'))=? AND BINARY JSON_UNQUOTE(JSON_EXTRACT(data,'$.sub'))=?)";
        array_push($bellArgs,$link,$name);
        if ($type==='listing' || $type==='program') {
            $match[]="(JSON_UNQUOTE(JSON_EXTRACT(data,'$.link'))=? AND BINARY JSON_UNQUOTE(JSON_EXTRACT(data,'$.sub'))=?)";
            array_push($bellArgs,$link,$type==='listing'?COURT_NEW:PASS_NEW);
        }
        $eventPairs[]='(source=? AND source_id=?)';
        array_push($eventArgs,$type,$id);
    }
    $match[]="(JSON_UNQUOTE(JSON_EXTRACT(data,'$.signup_business'))=? AND BINARY JSON_UNQUOTE(JSON_EXTRACT(data,'$.sub'))=?)";
    array_push($bellArgs,(string)$b,BUSINESS_NAME);
    foreach ([COURT_NAME,PASS_NAME,COURT_NEW,PASS_NEW] as $title) {
    $match[]="(notifiable_type=? AND notifiable_id=? AND JSON_UNQUOTE(JSON_EXTRACT(data,'$.kind'))='approval' AND
        JSON_UNQUOTE(JSON_EXTRACT(data,'$.link'))='/listings' AND (LOCATE(?,JSON_UNQUOTE(JSON_EXTRACT(data,'$.title')))>0))";
    array_push($bellArgs,USER_MODEL,$u,$title);
    }
    $bellScope="(notifiable_type=? AND notifiable_id=?) OR (type=? AND JSON_VALID(data) AND
        (JSON_UNQUOTE(JSON_EXTRACT(data,'$.link')) IN (?,?,?,?,?) OR JSON_UNQUOTE(JSON_EXTRACT(data,'$.signup_business'))=?))";
    $children['notifications']=[
        $bellScope,[USER_MODEL,$u,ALERT_MODEL,...$links,(string)$b],
        "type=? AND JSON_VALID(data) AND (".implode(' OR ',$match).')',[ALERT_MODEL,...$bellArgs],0,500];
    $submissions="event='staff_submission' AND (".implode(' OR ',$eventPairs).')';
    $decisionIds=[292,293,297,298,299,300];
    check55(count(array_unique($decisionIds))===6, 'check_decision_ids');
    $children['notification_deliveries']=[
        "($submissions) OR business_id=? OR recipient_id=? OR (source='approval_decision' AND source_id IN (?,?,?,?,?,?))",
        [...$eventArgs,$b,$u,...$decisionIds],
        "((($submissions) AND audience='provider' AND business_id IS NULL) OR
        (event IN ('review_approved','review_changes') AND source='approval_decision' AND source_id IN (?,?,?,?,?,?) AND audience='client' AND business_id=? AND recipient_id=?))
        AND channel='email' AND lease IS NULL AND state IN ('pending','preview','suppressed','retry','failed')",
        [...$eventArgs,...$decisionIds,$b,$u],0,500];
    $children['approval_decisions']=[
        "business_id=? OR venue_id IN (?,?) OR (".str_replace(['source_id','source'],['entity_id','entity_type'],implode(' OR ',$eventPairs)).")",
        [$b,$n,$s,...$eventArgs],
        "business_id=? AND ((id=292 AND actor_id=53853 AND entity_type='listing' AND entity_id=1286 AND venue_id=7527 AND decision='approved' AND review_version='b8df326fc2f7d9995614cffb5b7f923c47ed81f9c40a4c94f18bfdcdadbf2074' AND BINARY JSON_UNQUOTE(JSON_EXTRACT(reviewed,'$.name'))='Alto Court ap7m2') OR
         (id=293 AND actor_id=53853 AND entity_type='program' AND entity_id=7263 AND venue_id=7528 AND decision='approved' AND review_version='b497e6aae27e436a5cab91dfdc37e1266bbbec54e7db6ab177062c9475446efc' AND BINARY JSON_UNQUOTE(JSON_EXTRACT(reviewed,'$.name'))='Alto Pass ap7m2') OR
         (id=297 AND actor_id=53852 AND entity_type='listing' AND entity_id=1286 AND venue_id=7527 AND decision='approved' AND review_version='5d280c95b413014a5585346c3d71250433a909b16392d10f17e90c855fed03da' AND BINARY JSON_UNQUOTE(JSON_EXTRACT(reviewed,'$.name'))='Alto Court ap7m2') OR
         (id=298 AND actor_id=53853 AND entity_type='program' AND entity_id=7263 AND venue_id=7528 AND decision='approved' AND review_version='4788ba8cacabded3cb625210986cdf24b04fa5e20009103ed6edc1d36d243264' AND BINARY JSON_UNQUOTE(JSON_EXTRACT(reviewed,'$.name'))='Alto Pass ap7m2') OR
         (id=299 AND actor_id=53853 AND entity_type='listing' AND entity_id=1286 AND venue_id=7527 AND decision='changes_requested' AND review_version='c3a8eee9185cf7856befb554d566e6515e8c0cdf67426548ef792bf2b6b7909b' AND BINARY JSON_UNQUOTE(JSON_EXTRACT(reviewed,'$.name'))='Alto Centre Court ap7m2') OR
         (id=300 AND actor_id=53852 AND entity_type='program' AND entity_id=7263 AND venue_id=7528 AND decision='changes_requested' AND review_version='5ac3c415a0e293c1a7b9add07aebf9970550113aabc3da9cda430abfa55a0ce8' AND BINARY JSON_UNQUOTE(JSON_EXTRACT(reviewed,'$.name'))='Alto Plus ap7m2'))",[$b],6,6];
    $targets=$children+$roots;
    foreach (array_keys($targets) as $table) {
        check55(($engines[$table]??null)==='InnoDB', 'nontransactional_or_missing_'.$table);
    }
    $stage = 'lock';
    $db->beginTransaction();
    foreach (['users'=>[$u], 'businesses'=>[$b], 'venues'=>[$n,$s], 'listings'=>[$c], 'class_programs'=>[$p]] as $table=>$ids) {
        $query("SELECT id FROM `$table` WHERE id IN (".implode(',',$ids).') FOR UPDATE')->fetchAll();
    }
    $counts=[];
    $absent=true;
    foreach ($roots+$children as $table=>[$where,$args,$allowed,$values,$min,$max]) {
        $stage='scope_'.$table;
        $found=$count($table,$where,$args);
        $counts[$table]=$found;
        if (!$found) continue;
        $absent=false;
        check55($found<=$max && $count($table,"($where) AND ($allowed)",[...$args,...$values])===$found, 'data_mismatch_'.$table);
    }
    if ($absent) {
        $db->rollBack();
        report55('already_clean', ['remaining'=>0]);
        exit;
    }
    foreach ($targets as $table=>$plan) check55($counts[$table]>=$plan[4], 'required_row_missing_'.$table);

    // Do not let implicit cascades touch other records. Audits retain the actor email
    // and all recorded details. The existing actor FK alone becomes NULL on removal.
    $idsByRoot=['users'=>[$u],'businesses'=>[$b],'venues'=>[$n,$s],'listings'=>[$c],'class_programs'=>[$p]];
    foreach ($fks as [$table,$column,$root]) {
        check55((bool)preg_match('/^[a-zA-Z0-9_]+$/D',$table.$column), 'unknown_schema');
        if ($table==='audit_logs' && $column==='actor_id') continue;
        $stage="fk_".$table;
        $where="`$column` IN (".implode(',',$idsByRoot[$root]).')';
        [$allowed,$args]=$targets[$table]??['FALSE',[]];
        check55(!$query("SELECT 1 FROM `$table` WHERE ($where) AND NOT COALESCE(($allowed),FALSE) LIMIT 1",$args)->fetchColumn(), 'unexpected_link_'.$table);
    }
    $stage='removed_test_admins';
    check55($count('users','id IN (?,?)',[53852,53853])===0,'test_admin_still_present');
    check55($count('personal_access_tokens','tokenable_type=? AND tokenable_id IN (?,?)',[USER_MODEL,53852,53853])===0,'test_admin_token');
    $stage='protected_data';
    foreach ([
        'bookings'=>['user_id=? OR venue_id IN (?,?) OR listing_id=? OR program_id=?',[$u,$n,$s,$c,$p]],
        'payments'=>['user_id=? OR created_by=? OR collected_by_business_id=?',[$u,$u,$b]],
        'provider_wallets'=>['owner_user_id=?',[$u]],
        'business_wallets'=>['business_id=?',[$b]],
        'business_wallet_debts'=>['business_id=?',[$b]],
        'provider_payout_schedules'=>['business_id=?',[$b]],
        'membership_listing_subscriptions'=>['business_id=? OR program_id=? OR payer_id=?',[$b,$p,$u]],
        'membership_collections'=>['business_id=? OR program_id=?',[$b,$p]],
        'class_subscriptions'=>['program_id=?',[$p]],
        'provider_members'=>['program_id=?',[$p]],
        'business_subscriptions'=>['business_id=?',[$b]],
        'business_support_sessions'=>['business_id=?',[$b]],
        'provider_trial_agreements'=>['program_id=? OR owner_user_id=?',[$p,$u]],
        'customer_booking_credits'=>['user_id=?',[$u]],
        'model_has_permissions'=>['model_type=? AND model_id=?',[USER_MODEL,$u]],
        'uploads'=>['user_id=?',[$u]],
    ] as $table=>[$where,$args]) {
        $stage='protected_'.$table;
        check55(!$query("SELECT 1 FROM `$table` WHERE $where LIMIT 1",$args)->fetchColumn(),'protected_link_'.$table);
    }

    $removed=[];
    foreach ($children+array_reverse($roots,true) as $table=>[$where,$args,$allowed,$values]) {
        $stage='remove_'.$table;
        if (!$counts[$table]) continue;
        $removed[$table]=$query("DELETE FROM `$table` WHERE ($where) AND ($allowed)",[...$args,...$values])->rowCount();
        check55($removed[$table]===$counts[$table],'changed_count_'.$table);
    }
    $verify=static function() use ($targets,$count,&$stage): void {
        foreach ($targets as $table=>[$where,$args]) {
            $stage='verify_'.$table;
            check55($count($table,$where,$args)===0,'residue_'.$table);
        }
    };
    $verify();
    $stage='commit';
    $db->commit();
    $committed=true;
    $verify();
    report55('removed', ['counts'=>$removed,'remaining'=>0]);
} catch (Throwable $e) {
    if ($db && $db->inTransaction()) $db->rollBack();
    // Never emit a PDO error message, SQL, credentials, names or the original exception.
    report55($committed?'post_commit_check_failed':'refused',[
        'stage'=>$stage,'reason'=>$e instanceof QaGuard ? $e->getMessage() : 'exception_'.$e->getCode(),
        'driver_code'=>$e instanceof PDOException ? ($e->errorInfo[1]??null) : null,
    ]);
}
// Failure is reported to the deployment log without blocking application startup.
