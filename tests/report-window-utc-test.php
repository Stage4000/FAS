<?php
declare(strict_types=1);

namespace FAS\Utils {
    // Freeze only this isolated test process. Production has no injected clock.
    function time(): int { return $GLOBALS['reportWindowFixtureNow']; }
    function strtotime(string $datetime, ?int $baseTimestamp = null): int|false {
        return \strtotime($datetime, $baseTimestamp ?? time());
    }
}
namespace {
    if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
    require_once __DIR__.'/../src/utils/ErrorMonitor.php';
    use FAS\Utils\Analytics;
    use FAS\Utils\ErrorMonitor;
    class ReportWindowAnalytics extends Analytics {
        // Exercise the actual report SQL against explicit existing fixture tables.
        public function ensureTables(): void {}
    }
    class OtherDriverWindowPDO extends PDO {
        public function getAttribute(int $attribute): mixed {
            return $attribute === PDO::ATTR_DRIVER_NAME ? 'mysql' : parent::getAttribute($attribute);
        }
    }
    class OtherDriverWindowMonitor extends ErrorMonitor {
        public function ensureTables(): void {}
    }

    $checks = 0;
    $failures = [];
    function windowCheck($expected, $actual, string $label): void {
        global $checks, $failures;
        $checks++;
        if ($expected !== $actual) $failures[] = $label.': expected '.json_encode($expected).', got '.json_encode($actual);
    }
    function fixtureRows(PDO $db, int $cutoff, int $now, bool $otherDriver = false): array {
        // The real SQLite error monitor builds the production-shaped UTC-default table.
        if ($otherDriver) {
            $db->exec('CREATE TABLE error_monitor_events(id INTEGER PRIMARY KEY,area TEXT,severity TEXT,status TEXT,created_at TEXT,message TEXT)');
        } else {
            (new ErrorMonitor($db))->ensureTables();
        }
        $db->exec('CREATE TABLE analytics_sessions(session_id TEXT PRIMARY KEY,is_admin_session INTEGER);
            CREATE TABLE analytics_events(id INTEGER PRIMARY KEY,session_id TEXT,event_type TEXT,
                created_at TEXT,event_name TEXT,checkout_step TEXT,page_path TEXT)');
        $rows = [
            [1,'checkout','critical','open',$cutoff-7201],
            [2,'shipping','error','open',$cutoff-3601],
            [3,'paypal','error','resolved',$cutoff-1],
            [4,'shipping','critical','open',$cutoff],
            [5,'paypal','error','resolved',$cutoff+1],
            [6,'checkout','warning','open',$cutoff+1800],
            [7,'shipping','fatal','resolved',$now],
        ];
        $insertError=$db->prepare('INSERT INTO error_monitor_events(id,area,severity,status,created_at,message) VALUES(?,?,?,?,?,?)');
        $insertSession=$db->prepare('INSERT INTO analytics_sessions VALUES(?,0)');
        $insertEvent=$db->prepare("INSERT INTO analytics_events VALUES(?,?,'checkout_start',?,'checkout_start','checkout_start','/checkout')");
        foreach($rows as [$id,$area,$severity,$status,$timestamp]) {
            $stored=gmdate('Y-m-d H:i:s',$timestamp);
            $insertError->execute([$id,$area,$severity,$status,$stored,'Synthetic error']);
            $insertSession->execute(['fixture-'.$id]);
            $insertEvent->execute([$id,'fixture-'.$id,$stored]);
        }
        return $rows;
    }
    function snapshot(PDO $db): array {
        return [
            $db->query('SELECT * FROM error_monitor_events ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
            $db->query('SELECT * FROM analytics_events ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
            $db->query('SELECT * FROM analytics_sessions ORDER BY session_id')->fetchAll(PDO::FETCH_ASSOC),
            (int)$db->query('SELECT total_changes()')->fetchColumn(),
        ];
    }
    function readWindow(ErrorMonitor $monitor, ReportWindowAnalytics $analytics, int $days): array {
        $summary=$monitor->getSummary($days);
        $areas=[];
        foreach($monitor->getCountsByArea($days) as $a) $areas[$a['area']]=[(int)$a['total'],(int)$a['open_total'],$a['last_seen']];
        ksort($areas);
        $recent=array_map('intval',array_column($monitor->getRecentEvents($days),'id'));
        $filtered=array_map('intval',array_column($monitor->getRecentEvents($days,1,'shipping','open'),'id'));
        $checkout=array_column($analytics->getCheckoutDropoff($days),'count','stage');
        return ['summary'=>$summary,'areas'=>$areas,'recent'=>$recent,'filtered'=>$filtered,'analytics'=>$checkout['Checkout started']];
    }
    function expectedWindow(array $rows,int $monitorCutoff,int $analyticsCutoff): array {
        $summary=['total'=>0,'open'=>0,'critical'=>0,'resolved'=>0];
        $areas=[];$recent=[];$filtered=[];$analytics=0;
        foreach($rows as [$id,$area,$severity,$status,$at]) {
            if($at >= $analyticsCutoff) $analytics++;
            if($at < $monitorCutoff) continue;
            $summary['total']++; $summary[$status]++;
            if(in_array($severity,['critical','fatal'],true)) $summary['critical']++;
            $areas[$area]??=[0,0,''];
            $areas[$area][0]++; if($status==='open')$areas[$area][1]++;
            $areas[$area][2]=max($areas[$area][2],gmdate('Y-m-d H:i:s',$at));
            $recent[]=$id; if($area==='shipping'&&$status==='open')$filtered[]=$id;
        }
        ksort($areas);
        return ['summary'=>$summary,'areas'=>$areas,'recent'=>array_reverse($recent),
            'filtered'=>array_slice(array_reverse($filtered),0,1),'analytics'=>$analytics];
    }

    $originalZone=date_default_timezone_get();
    try {
        foreach (['winter'=>'2026-01-10T18:00:00Z','spring-forward'=>'2026-03-08T18:00:00Z',
            'fall-back'=>'2026-11-01T18:00:00Z'] as $season=>$anchor) {
            $GLOBALS['reportWindowFixtureNow']=$now=\strtotime($anchor);
            foreach([1,7,30,90,365] as $days) {
                $cutoff=$now-$days*86400;
                $db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
                $rows=fixtureRows($db,$cutoff,$now);
                $before=snapshot($db);
                $monitor=new ErrorMonitor($db);$analytics=new ReportWindowAnalytics($db);
                $expected=expectedWindow($rows,$cutoff,$cutoff);
                foreach(['UTC','America/Chicago'] as $zone) {
                    date_default_timezone_set($zone);
                    $got=readWindow($monitor,$analytics,$days);
                    foreach($expected as $key=>$value) windowCheck($value,$got[$key],"$season $days $zone $key");
                    if($days===30) {
                        windowCheck($monitor->getSummary(30),$monitor->getSummary(),"$season $zone summary default=30");
                        windowCheck($monitor->getCountsByArea(30),$monitor->getCountsByArea(),"$season $zone areas default=30");
                        windowCheck($monitor->getRecentEvents(30),$monitor->getRecentEvents(),"$season $zone recent default=30");
                    }
                    if($days===1) {
                        foreach([0,-7] as $invalid) {
                            windowCheck($analytics->getCheckoutDropoff(1),$analytics->getCheckoutDropoff($invalid),"$season $zone analytics lower clamp $invalid");
                        }
                        windowCheck(expectedWindow($rows,$now,$cutoff),readWindow($monitor,$analytics,0),"$season $zone direct zero-day boundary");
                        windowCheck(expectedWindow($rows,$now+86400,$cutoff),readWindow($monitor,$analytics,-1),"$season $zone direct negative range");
                        windowCheck(expectedWindow($rows,$now+7*86400,$cutoff),readWindow($monitor,$analytics,-7),"$season $zone direct negative seven-day range");
                        // These direct unsupported ranges must not silently wrap to
                        // unrelated timestamps or broaden a report's result.
                        foreach ([PHP_INT_MIN,PHP_INT_MAX,intdiv(PHP_INT_MIN,86400),-10000000,10000000] as $extreme) {
                            foreach (['getSummary','getCountsByArea','getRecentEvents'] as $method) {
                                $outcome='returned';
                                try { $monitor->$method($extreme); }
                                catch (InvalidArgumentException $e) { $outcome='rejected'; }
                                catch (Throwable $e) { $outcome=get_class($e); }
                                windowCheck('rejected',$outcome,"$season $zone $method rejects out-of-domain range $extreme");
                            }
                        }
                    }
                    if($days===365) windowCheck($analytics->getCheckoutDropoff(365),$analytics->getCheckoutDropoff(400),"$season $zone analytics upper clamp");
                    windowCheck($before,snapshot($db),"$season $days $zone no writes to stored rows");
                }
                // The unsupported alternate driver retains its previous local-time
                // ErrorMonitor and UTC-formatted local-relative Analytics cutoffs.
                // This is only a mocked driver branch, not a MySQL acceptance test.
                if($days===7) {
                    $other=new OtherDriverWindowPDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
                    $altRows=fixtureRows($other,$cutoff,$now,true);$altBefore=snapshot($other);
                    $altMonitor=new OtherDriverWindowMonitor($other);$altAnalytics=new ReportWindowAnalytics($other);
                    foreach(['UTC','America/Chicago'] as $zone) {
                        date_default_timezone_set($zone);
                        $legacyAnalytics=\strtotime('-7 days',$now);
                        $legacyMonitor=\strtotime(date('Y-m-d H:i:s',$legacyAnalytics).' UTC');
                        $expectedAlt=expectedWindow($altRows,$legacyMonitor,$legacyAnalytics);
                        $gotAlt=readWindow($altMonitor,$altAnalytics,7);
                        windowCheck($expectedAlt,$gotAlt,"$season $zone alternate-driver original arithmetic");
                        windowCheck($altBefore,snapshot($other),"$season $zone alternate no writes");
                    }
                }
            }
        }
    } finally { date_default_timezone_set($originalZone); }

    if($failures) {
        foreach($failures as $failure) fwrite(STDERR,$failure."\n");
        exit(1);
    }
    echo "PASS $checks frozen UTC rolling-window assertions across SQLite diagnostics and analytics, including DST; synthetic reads only.\n";
}
