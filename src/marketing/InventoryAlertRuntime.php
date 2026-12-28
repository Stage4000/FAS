<?php
declare(strict_types=1);
namespace FAS\Marketing;
require_once __DIR__.'/InventoryAlertHttp.php';
require_once __DIR__.'/InventoryAlertWorker.php';

/** Assemble a specifically approved private alert runtime without implicit setup or mail transport. */
final class InventoryAlertRuntime
{
    private InventoryAlertHttp $http;
    private InventoryAlertWorker $worker;

    private static function databaseIdentity(\PDO $db,bool $readOnly):string
    {
        if($db->getAttribute(\PDO::ATTR_DRIVER_NAME)!=='sqlite'||$db->getAttribute(\PDO::ATTR_ERRMODE)!==\PDO::ERRMODE_EXCEPTION||
            (int)$db->query('PRAGMA query_only')->fetchColumn()!==($readOnly?1:0))throw new \InvalidArgumentException('Explicit protected database required.');
        $rows=$db->query('PRAGMA database_list')->fetchAll(\PDO::FETCH_ASSOC);
        if(count($rows)!==1||$rows[0]['name']!=='main'||!is_string($rows[0]['file'])||$rows[0]['file']==='')throw new \InvalidArgumentException('Separate file-backed databases required.');
        $path=$rows[0]['file'];$canonical=realpath($path);
        if($canonical===false||$canonical!==$path||!is_file($path))throw new \InvalidArgumentException('Canonical database required.');
        for($part=$path;dirname($part)!==$part;$part=dirname($part))if(is_link($part))throw new \InvalidArgumentException('Linked database.');
        $stat=stat($path);if($stat===false)throw new \RuntimeException('Database identity unavailable.');
        return $stat['dev'].':'.$stat['ino'];
    }
    private static function admission(\PDO $db,array $policy,callable $clock):InventoryAlertAdmission
    {
        $expected=['secret','actor_limit','recipient_limit','global_limit','window_seconds'];
        if(count($policy)!==count($expected)||array_diff($expected,array_keys($policy))||!is_string($policy['secret']))throw new \InvalidArgumentException('Exact private quota policy required.');
        foreach(array_slice($expected,1) as $key)if(!is_int($policy[$key]))throw new \InvalidArgumentException('Explicit integer quota required.');
        return new InventoryAlertAdmission($db,$policy['secret'],$policy['actor_limit'],$policy['recipient_limit'],$policy['global_limit'],$policy['window_seconds'],$clock);
    }

    /** Read only static table shape and uniqueness, never private row values. */
    private static function table(\PDO $db,string $name,array $columns,array $primary,array $unique=[]):void
    {
        $schema=$db->prepare("SELECT type FROM sqlite_master WHERE name=?");$schema->execute([$name]);
        if($schema->fetchColumn()!=='table')throw new \RuntimeException('Private schema unavailable.');
        $rows=$db->query('PRAGMA table_info('.$name.')')->fetchAll(\PDO::FETCH_ASSOC);
        $keys=array_filter($rows,static fn($row)=>(int)$row['pk']>0);usort($keys,static fn($a,$b)=>(int)$a['pk']<=>(int)$b['pk']);
        if(array_diff($columns,array_column($rows,'name'))||array_column($keys,'name')!==$primary)throw new \RuntimeException('Private schema identity unavailable.');
        if(!$unique)return;
        $available=[];
        foreach($db->query('PRAGMA index_list('.$name.')')->fetchAll(\PDO::FETCH_ASSOC) as $index){
            if((int)$index['unique']!==1)continue;
            $fields=array_column($db->query('PRAGMA index_info('.$db->quote($index['name']).')')->fetchAll(\PDO::FETCH_ASSOC),'name');
            if((int)$index['partial']===0)$available[]=[$fields,false];
            elseif($name==='inventory_alert_requests'&&$index['name']==='inventory_alert_open_scope'){
                $statement=$db->prepare("SELECT sql FROM sqlite_master WHERE type='index' AND name=? AND tbl_name=?");$statement->execute([$index['name'],$name]);
                $sql=$statement->fetchColumn();
                if(is_string($sql)&&preg_match("/\\bWHERE\\s+status\\s+IN\\s*\\(\\s*'pending'\\s*,\\s*'active'\\s*\\)\\s*$/iD",$sql))$available[]=[$fields,true];
            }
        }
        foreach($unique as $required)if(!in_array($required,$available,true))throw new \RuntimeException('Unique private schema boundary unavailable.');
    }

    public function __construct(\PDO $privateDb,\PDO $innerQuotaDb,\PDO $outerQuotaDb,\PDO $catalogDb,
        string $approvedOrigin,int $confirmationTtl,int $activeTtl,int $closedRetentionSeconds,int $staleAgeSeconds,
        array $innerPolicy,array $outerPolicy,callable $verification,callable $inventoryTransport,callable $clock,?callable $categoryTree=null)
    {
        $identities=[self::databaseIdentity($privateDb,false),self::databaseIdentity($innerQuotaDb,false),self::databaseIdentity($outerQuotaDb,false),self::databaseIdentity($catalogDb,true)];
        if(count(array_unique($identities))!==4)throw new \InvalidArgumentException('Private, inner, outer and query-only catalog stores must be distinct.');
        $inner=self::admission($innerQuotaDb,$innerPolicy,$clock);$outer=self::admission($outerQuotaDb,$outerPolicy,$clock);
        if(hash_equals($innerPolicy['secret'],$outerPolicy['secret']))throw new \InvalidArgumentException('Independent private quota keys required.');
        // Exact required shape and key presence without reading customer payload or creating/repairing tables.
        self::table($privateDb,'inventory_alert_requests',['id','email','scope_json','scope_hash','consent_version','consented_at','status','confirm_hash','cancel_hash','confirm_expires','verified_at','active_expires','baseline_json','closed_at','verified_recipient_hash','pending_recipient_hash'],['id'],[[['confirm_hash'],false],[['cancel_hash'],false],[['email','scope_hash'],true]]);
        self::table($privateDb,'inventory_alert_confirmations',['request_id','submission_key','state','receipt_hash'],['request_id'],[[['submission_key'],false]]);
        self::table($privateDb,'inventory_alert_deliveries',['request_id','candidate_id','fingerprint','scope_hash','submission_key','claim_hash','status','reserved_at','started_at','finished_at','receipt_hash'],['request_id'],[[['submission_key'],false]]);
        foreach([$innerQuotaDb,$outerQuotaDb] as $quota){
            self::table($quota,'inventory_alert_quota_state',['id','binding','clock','started','used'],['id']);
            self::table($quota,'inventory_alert_quota',['kind','token','used'],['kind','token']);
        }
        $catalogDb->query('SELECT id,sku,source,ebay_item_id,manufacturer,model,quantity,is_active,show_on_website,price,sale_price,website_override_cents FROM products LIMIT 0');
        $message=new InventoryAlertMessage($approvedOrigin);$catalog=new InventoryAlertCatalog($catalogDb,$categoryTree);
        // The legacy internal envelope carries separate capabilities for its
        // own private tests; the approved transport only needs the prepared
        // message, purpose recipient and reconciliation identities, not copies
        // of the raw tokens or the internal catalog path.
        $verificationAdapter=static fn(array $payload)=>$verification([
            'request_id'=>$payload['request_id'],'submission_key'=>$payload['submission_key'],
            'recipient'=>$payload['recipient'],'message'=>$payload['message'],
        ]);
        $enrollment=new InventoryAlertEnrollment($privateDb,$confirmationTtl,$activeTtl,[$catalog,'discover'],$verificationAdapter,$clock,[$inner,'admit'],$categoryTree,$message);
        $this->http=new InventoryAlertHttp($approvedOrigin,$enrollment,$outer);
        $dispatch=new InventoryAlertDispatch($privateDb,$confirmationTtl,$activeTtl,$clock,$message,$inventoryTransport);
        $maintenance=new InventoryAlertMaintenance($privateDb,$confirmationTtl,$activeTtl,$closedRetentionSeconds,$staleAgeSeconds,$clock);
        $this->worker=new InventoryAlertWorker($dispatch,$catalog,$maintenance);
    }
    public function http():InventoryAlertHttp{return $this->http;}
    public function worker():InventoryAlertWorker{return $this->worker;}
}
