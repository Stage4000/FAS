<?php
declare(strict_types=1);
namespace FAS\Payments;

/** Read-only proof of the private durable order/receipt identities; no migration or repair. */
final class PaidOrderNoticeSchema
{
    private const INTENTS = [
        'order_id'=>['INTEGER',0,1], 'capture_hash'=>['TEXT',1,0], 'payment_method'=>['TEXT',1,0],
        'settlement'=>['TEXT',1,0], 'shipping_state'=>['TEXT',1,0], 'provider'=>['TEXT',0,0],
        'courier_name'=>['TEXT',0,0], 'service_name'=>['TEXT',0,0], 'quoted_cents'=>['INTEGER',0,0],
        'currency'=>['TEXT',0,0], 'status'=>['TEXT',1,0], 'created_at'=>['INTEGER',1,0],
    ];
    private const RECEIPTS = [
        'order_id'=>['INTEGER',0,1], 'submission_key'=>['TEXT',1,0], 'claim_hash'=>['TEXT',0,0],
        'status'=>['TEXT',1,0], 'started_at'=>['INTEGER',1,0], 'finished_at'=>['INTEGER',0,0],
        'receipt_hash'=>['TEXT',0,0],
    ];

    private static function table(\PDO $db,string $table,array $shape,string $identity):bool
    {
        try{
            if($db->getAttribute(\PDO::ATTR_DRIVER_NAME)!=='sqlite'||$db->getAttribute(\PDO::ATTR_ERRMODE)!==\PDO::ERRMODE_EXCEPTION)return false;
            // A TEMP table or view must not shadow the proven physical main table.
            $s=$db->prepare("SELECT type FROM sqlite_temp_master WHERE name=?");$s->execute([$table]);
            if($s->fetchColumn()!==false)return false;
            $s=$db->prepare("SELECT type FROM main.sqlite_master WHERE name=?");$s->execute([$table]);
            if($s->fetchColumn()!=='table')return false;
            $actual=[];
            foreach($db->query('PRAGMA main.table_xinfo('.$table.')')->fetchAll(\PDO::FETCH_ASSOC) as $column){
                if((int)$column['hidden']!==0||$column['dflt_value']!==null)return false;
                $actual[$column['name']]=[strtoupper($column['type']),(int)$column['notnull'],(int)$column['pk']];
            }
            if($actual!==$shape)return false;
            foreach($db->query('PRAGMA main.index_list('.$table.')')->fetchAll(\PDO::FETCH_ASSOC) as $index){
                if((int)$index['unique']!==1||(int)$index['partial']!==0)continue;
                // SQLite supplies the name; quote it as an identifier, never interpolate it raw.
                $name='"'.str_replace('"','""',$index['name']).'"';
                $keys=array_values(array_filter($db->query('PRAGMA main.index_xinfo('.$name.')')->fetchAll(\PDO::FETCH_ASSOC),
                    static fn($column)=>(int)$column['key']===1));
                if(count($keys)===1&&$keys[0]['name']===$identity&&$keys[0]['coll']==='BINARY')return true;
            }
            return false;
        }catch(\Throwable $e){return false;}
    }
    public static function intentReady(\PDO $db):bool
    {
        return self::table($db,'paid_order_notice_intents',self::INTENTS,'capture_hash');
    }
    public static function ready(\PDO $db):bool
    {
        return self::intentReady($db)&&self::table($db,'paid_order_notice_receipts',self::RECEIPTS,'submission_key');
    }
}
