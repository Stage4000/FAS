<?php
declare(strict_types=1);
namespace FAS\Payments;
require_once __DIR__.'/ShowcaseRewardReservations.php';
foreach (['Photo','Submission','Repository','PrivateStorage','RewardVerification'] as $name)
    require_once __DIR__.'/../showcase/Showcase'.$name.'.php';

/** Explicitly configured, existing private storage; absent/default-off never
 * opens a database and never authorizes a reward. */
final class ShowcaseRewardCheckout
{
    public static function withConfigured(\PDO $commerce,$config,string $code,string $email,callable $work)
    {
        if (!is_array($config) || ($config['enabled']??null)!==true || ($config['max_redemptions']??null)!==1
            || ($config['redemption_binding']??null)!=='verified_email') self::unavailable();
        try {
            $roots=$config['public_roots']??[];
            if(!is_array($roots) || !$roots) self::unavailable();
            $roots[]=dirname(__DIR__,2);
            $source=\FAS\Showcase\ShowcasePrivateStorage::open($config['source_path'],$roots,static fn()=>false,1,1);
            $proof=\FAS\Showcase\ShowcasePrivateStorage::openRewardLedger($config['proof_path'],$roots);
            $source->requireSeparateRewardStore($commerce);
            self::separate($proof,$commerce);
            $verified=new \FAS\Showcase\ShowcaseRewardVerification($source,$proof,$config['secret'],1);
            return $verified->withCheckoutReward($code,$email,$work);
        } catch (CheckoutProblem $e) {throw $e;}
        catch (\Throwable $e) {self::unavailable();}
    }
    private static function separate(\PDO $a,\PDO $b):void
    {
        $identity=static function(\PDO $db):array {
            if($db->getAttribute(\PDO::ATTR_DRIVER_NAME)!=='sqlite')self::unavailable();
            $rows=$db->query('PRAGMA database_list')->fetchAll(\PDO::FETCH_ASSOC);
            $main=array_values(array_filter($rows,static fn($r)=>$r['name']==='main'));
            if(count($main)!==1 || array_filter($rows,static fn($r)=>!in_array($r['name'],['main','temp'],true)))self::unavailable();
            $stat=@stat($main[0]['file']);if(!$stat)self::unavailable();return [$stat['dev'],$stat['ino']];
        };
        if($identity($a)===$identity($b))self::unavailable();
    }
    private static function unavailable():never
    {
        throw new CheckoutProblem('reward_unavailable','This Showcase reward is unavailable. Check the code and verified email or contact support.',409);
    }
}
