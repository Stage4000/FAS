<?php
declare(strict_types=1);
namespace FAS\Payments;

require_once __DIR__.'/PaidOrderNoticeDelivery.php';

/** Finite, explicit private worker; no scheduler, recipient or sender ships. */
final class PaidOrderNoticeWorker
{
    private \PDO $db;
    private PaidOrderNoticeDelivery $delivery;
    private $adapter;
    public function __construct(\PDO $db,?callable $approvedAdapter=null,?callable $clock=null)
    {
        if($db->getAttribute(\PDO::ATTR_DRIVER_NAME)!=='sqlite'||$db->getAttribute(\PDO::ATTR_ERRMODE)!==\PDO::ERRMODE_EXCEPTION){
            throw new \InvalidArgumentException('Order SQLite with exception mode required.');
        }
        $this->db=$db;$this->delivery=new PaidOrderNoticeDelivery($db,$clock);$this->adapter=$approvedAdapter;
    }

    /** Only durable fresh intent rows. No scan of historical orders; no implicit setup. */
    public function batch(int $after,int $limit,int $holdAge):array
    {
        if($after<0||$limit<1||$limit>500||$holdAge<60||$holdAge>86400)throw new \InvalidArgumentException('Explicit bounded private worker policy required.');
        $result=['status'=>'unavailable','scanned'=>0,'accepted'=>0,'unknown'=>0,'not_submitted'=>0,'withdrawn'=>0,
            'inactive'=>0,'invalid'=>0,'held'=>0,'stale_held'=>0,'next_cursor'=>null];
        // No private SQL or maintenance without an explicitly bound approved adapter.
        if($this->adapter===null)return $result;
        try{
            if(!PaidOrderNoticeSchema::ready($this->db))return $result;
            $result['stale_held']=$this->delivery->holdStale($holdAge,$limit);
            $s=$this->db->prepare("SELECT i.order_id FROM paid_order_notice_intents i WHERE i.status='queued' AND i.order_id>?
                AND NOT EXISTS(SELECT 1 FROM paid_order_notice_receipts r WHERE r.order_id=i.order_id) ORDER BY i.order_id LIMIT ?");
            $s->bindValue(1,$after,\PDO::PARAM_INT);$s->bindValue(2,$limit+1,\PDO::PARAM_INT);$s->execute();$ids=$s->fetchAll(\PDO::FETCH_COLUMN);$s->closeCursor();
            $more=count($ids)>$limit;$cursor=$after;
            // Finite cursor avoids invalid/inactive/held low IDs starving newer intentions.
            foreach(array_slice($ids,0,$limit) as $id){
                if(!is_int($id)||$id<1||$id<=$cursor)throw new \RuntimeException('Invalid durable notice identity.');
                $state=$this->delivery->attempt($id,$this->adapter);
                if(!array_key_exists($state,$result)||!in_array($state,['accepted','unknown','not_submitted','withdrawn','inactive','invalid','held'],true))throw new \RuntimeException('Invalid private outcome.');
                $result[$state]++;$result['scanned']++;$cursor=$id;
            }
            $result['status']='processed';$result['next_cursor']=$more?$cursor:null;
        }catch(\Throwable $error){
            // Partial attempts may have durable receipts. Do not report success,
            // leak provider or SQL details, or automatically repeat a failing batch.
            $result['status']='unavailable';$result['next_cursor']=null;
        }
        return $result;
    }
}
