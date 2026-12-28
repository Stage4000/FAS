<?php
declare(strict_types=1);
namespace FAS\Marketing;
require_once __DIR__.'/InventoryAlertCatalog.php';
require_once __DIR__.'/InventoryAlertDispatch.php';
require_once __DIR__.'/InventoryAlertMaintenance.php';

/** Explicit private operator binding; no sender, scheduler or implicit setup. */
final class InventoryAlertWorker
{
    public function __construct(private ?InventoryAlertDispatch $dispatch = null,
        private ?InventoryAlertCatalog $catalog = null, private ?InventoryAlertMaintenance $maintenance = null) {}

    public function dispatch(int $after,int $limit):array
    {
        if($after<0||$limit<1||$limit>100)throw new \InvalidArgumentException('Invalid dispatch bounds.');
        if($this->dispatch===null||$this->catalog===null)return ['status'=>'unavailable'];
        return $this->dispatch->runBatch(
            fn(array $scope)=>$this->catalog->discover($scope),
            fn(int $id,array $scope)=>$this->catalog->readCurrent($id,$scope),$after,$limit);
    }

    public function maintain(int $limit):array
    {
        if($limit<1||$limit>500)throw new \InvalidArgumentException('Invalid maintenance bounds.');
        if($this->maintenance===null)return ['status'=>'unavailable'];
        return ['status'=>'maintained']+$this->maintenance->maintain($limit);
    }
}
