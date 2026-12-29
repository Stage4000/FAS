"""Exercise exact CLI generated-mail adapters with built-in PHP mail disabled.
All addresses and state are isolated fixtures; no SMTP, provider, or site writes."""
from pathlib import Path
import json, os, shutil, subprocess, tempfile

root = Path(__file__).resolve().parents[1]
php = shutil.which("php")
assert php
checks = 0
def check(value, label):
    global checks
    assert value, label
    checks += 1

mock = r"""<?php
if (function_exists('mail')) throw new RuntimeException('Real mail must be disabled.');
if (!function_exists('mail')) { function mail($to,$subject,$body,$headers,...$extra): bool {
    $record=['to'=>$to,'subject'=>$subject,'headers'=>explode("\r\n",$headers),'extra'=>count($extra)];
    file_put_contents(getenv('FAS_MOCK_RECEIPT'),json_encode($record,JSON_THROW_ON_ERROR)."\n",FILE_APPEND);
    return true;
} }
function fixture_mail(string $kind): array {
    $m=['to'=>'fixture@example.invalid','subject'=>$kind,'body'=>'Synthetic fixture only',
        'from'=>'noreply@flipandstrip.com','reply_to'=>'support@flipandstrip.com'];
    if($kind==='cart')$m['reply_to']='cart-support@example.invalid';
    $bad=getenv('FAS_MOCK_BAD');
    if($bad){
        [$field,$case]=explode(':',$bad,2);
        if($case==='newline')$m[$field]="mail@example.invalid\r\nBcc: other@example.invalid";
        elseif($case==='control')$m[$field]="mail@example.invalid\0";
        elseif($case==='invalid')$m[$field]='not-an-address';
        elseif($case==='type')$m[$field]=['mail@example.invalid'];
    }
    return $m;
}
"""
growth = r"""<?php
require __DIR__.'/mock-mail.php';
final class FixtureGrowth {
    public function run($sql){return (new PDO('sqlite::memory:'))->query('SELECT 1');}
    public function reconcile(): void {}
    public function confirmationReady():bool{return true;}
    public function ready():bool{return false;}
    public function sendConfirmationBatch(callable $sender,int $limit,?string $recipient,int $cutoff):array{
        return ['sent'=>(int)$sender(fixture_mail('newsletter'))];
    }
    public function sendBatch(callable $sender):array{
        $n=(int)$sender(fixture_mail('newsletter'));
        $n+=(int)$sender(fixture_mail('cart'));
        return ['sent'=>$n];
    }
}
function fas_growth(){return new FixtureGrowth();}
"""
shipping = r"""<?php
namespace FAS\Shipping {
    final class ShippingConfig {
        static function load():array{return ['mode'=>'easyship','parcel_data_verified'=>false,'carriers'=>[],'cache_path'=>'synthetic'];}
        static function ready(array $c,string $n,bool $checkout):bool{return false;}
    }
    final class ShippingCache {
        private $db;
        function __construct($path,$init){$this->db=new \PDO('sqlite::memory:');$this->db->exec('CREATE TABLE shipping_notifications(id INTEGER)');}
        function database(){return $this->db;}
        function health():array{return ['healthy'=>true];}
    }
    final class ShippingOrder {
        static function installed($db):bool{return true;}
        static function directReady($db):bool{return false;}
    }
    final class ShippingNotifications {
        function __construct($cache,$orders,$config){}
        function health():array{return ['initialized'=>true];}
        function sendBatch(callable $adapter):array{return ['accepted'=>(int)$adapter(\fixture_mail('tracking'))];}
    }
}
namespace FAS\Config {
    final class Database {
        static function getInstance(){return new self();}
        function getConnection(){return new \PDO('sqlite::memory:');}
    }
}
namespace {
    require __DIR__.'/../../includes/mock-mail.php';
}
"""

with tempfile.TemporaryDirectory(prefix="fas-generated-mail-fixture-") as d:
    base = Path(d)
    for rel in ["scripts","includes","src/shipping","src/config"]:
        (base/rel).mkdir(parents=True, exist_ok=True)
    for name in ["confirmation-scheduler.php","growth-maintenance.php","shipping-maintenance.php"]:
        shutil.copyfile(root/"scripts"/name, base/"scripts"/name)
    (base/"includes/mock-mail.php").write_text(mock)
    (base/"includes/growth.php").write_text(growth)
    (base/"src/shipping/ShippingConfig.php").write_text(shipping)
    for name in ["ShippingCache","ShippingOrder","ShippingLabelOperations","ShippingLabelCancellations","ShippingTracking",
                 "ShippingTrackingService","ShippingNotifications","ShippingReadiness","ShippingCatalogReadiness"]:
        (base/"src/shipping"/(name+".php")).write_text("<?php\n")
    (base/"src/config/Database.php").write_text("<?php\n")
    receipt = base/"receipt.jsonl"
    def run(script, args, bad=None):
        receipt.unlink(missing_ok=True)
        env = os.environ.copy()
        env["FAS_MOCK_RECEIPT"] = str(receipt)
        env.pop("FAS_MOCK_BAD", None)
        if bad: env["FAS_MOCK_BAD"] = bad
        proc = subprocess.run([php,"-d","disable_functions=mail,curl_exec,curl_multi_exec,fsockopen,pfsockopen,stream_socket_client",
                               str(base/"scripts"/script),*args],env=env,cwd=base,capture_output=True,text=True,timeout=20)
        records = [json.loads(line) for line in receipt.read_text().splitlines()] if receipt.exists() else []
        return proc, records
    def expected(records, kinds):
        check([r["subject"] for r in records] == kinds, "Expected isolated generated-mail adapter count and purpose")
        for r in records:
            reply = "cart-support@example.invalid" if r["subject"] == "cart" else "support@flipandstrip.com"
            check(r["headers"] == ['From: "Flip and Strip Cycles" <noreply@flipandstrip.com>',
                f"Reply-To: {reply}", "MIME-Version: 1.0", "Content-Type: text/plain; charset=UTF-8",
                "Content-Transfer-Encoding: 8bit"], "Exact quoted display, unchanged configured mailbox, explicit Reply-To and plain MIME")
            check(r["to"] == "fixture@example.invalid" and r["extra"] == 0, "Recipient and envelope argument scope unchanged")
    dedicated = ("confirmation-scheduler.php",["send-new","--deliver","--after-id=0"])
    general = ("growth-maintenance.php",["send","--deliver"])
    track = ("shipping-maintenance.php",["send-notifications","--deliver"])
    for (script,args),kinds in [(dedicated,["newsletter"]),(general,["newsletter","cart"]),(track,["tracking"])]:
        proc, records = run(script,args)
        check(proc.returncode == 0, "Actual CLI adapter fixture completes: "+script+" "+proc.stderr[:300])
        expected(records,kinds)
    for script,args in [dedicated,general]:
        for field in ["from","reply_to","to"]:
            for case in ["newline","control","invalid","type"]:
                proc,records=run(script,args,f"{field}:{case}")
                check(proc.returncode != 0 and not records, "Invalid mailbox never invokes mock mail")
                check("Invalid " in proc.stderr and "other@example.invalid" not in proc.stderr,
                      "Invalid mailbox rejection remains generic")
    proc,records=run(dedicated[0],["check"])
    check(proc.returncode == 0 and not records, "Check path must never call mock mail")

# Example defaults and deployment-owned overrides. Never alter actual config.
env=os.environ.copy();env.pop("FAS_SHIPPING_REPLY_TO",None)
for override in [None,"fixture-override@example.invalid"]:
    if override: env["FAS_SHIPPING_REPLY_TO"]=override
    result=subprocess.run([php,"-r",f'$c=require {json.dumps(str(root/"src/config/shipping.example.php"))}; echo json_encode($c["notifications"]);'],
                          env=env,capture_output=True,text=True,check=True)
    cfg=json.loads(result.stdout)
    check(cfg["reply_to"]==(override or "support@flipandstrip.com"),"Shipping reply default/explicit override")
    check(cfg["enabled"] is False and cfg["delivery_verified"] is False and cfg["not_before"]==0,
          "Shipping activation and verification remain off")
check("'reply_to_email' => 'support@flipandstrip.com'" in (root/"src/config/config.example.php").read_text(),"Site Reply-To default")
check((root/"admin/settings.php").read_text().count("$config['site']['reply_to_email'] ?? 'support@flipandstrip.com'")==2,
      "Admin form and save fallback match public support")
print(f"PASS {checks} exact generated-mail adapter/header checks; built-in mail disabled, no actual mail.")
