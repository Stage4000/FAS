"""Actual dormant verification negative controls, isolated source copies only."""
from pathlib import Path
import os, shutil, subprocess, tempfile
root=Path(__file__).resolve().parents[1]
php=shutil.which('php');assert php
paths=['src/showcase/ShowcasePhoto.php','src/showcase/ShowcaseSubmission.php','src/showcase/ShowcaseRepository.php','src/showcase/ShowcaseRewardVerification.php','src/showcase/ShowcaseRewardVerificationMessage.php','.htaccess','tests/showcase-reward-verification-test.php']
original={p:(root/p).read_bytes() for p in paths}
cases=[
 ('committed retry binding','src/showcase/ShowcaseRepository.php',"!$binding || !hash_equals($binding['retry_key_sha256'], $retryHash)","!$binding",'Expected rejection: foreign retry key denied'),
 ('committed payload integrity','src/showcase/ShowcaseRepository.php',"!hash_equals($binding['payload_sha256'], $payloadHash)","false",'Expected rejection: committed payload drift before any intent denied'),
 ('withdrawal or rejection hold','src/showcase/ShowcaseRepository.php',"!in_array($row['status'], ['pending_review','approved'], true)","false",'Expected rejection: rejected policy remains held'),
 ('recipient proof signature','src/showcase/ShowcaseRewardVerification.php',"!hash_equals($this->proof($row),$proof)","false",'Expected rejection: wrong proof denied'),
 ('verified identity uniqueness','src/showcase/ShowcaseRewardVerification.php',"if ($existing && $existing['verified_at'] !== null)","if (false)",'second same verified address cannot get new proof'),
 ('message fragment only','src/showcase/ShowcaseRewardVerificationMessage.php',"/showcase/verify-email#challenge=","/showcase/verify-email?challenge=",'verification capabilities require a fragment'),
 ('message expiry','src/showcase/ShowcaseRewardVerificationMessage.php',"$intent['expires_at']<=$now","false",'Expected rejection: expired/future-bound private message is invalid'),
 ('message private recipient','src/showcase/ShowcaseRewardVerificationMessage.php',"'Flip & Strip',","$intent['recipient'], 'Flip & Strip',",'no recipient, internal ID, reward promotion or capability in subject'),
]
for label,path,before,after,expected in cases:
    with tempfile.TemporaryDirectory(prefix='fas-dormant-verification-guard-') as d:
        dest=Path(d)
        for rel,data in original.items():
            p=dest/rel;p.parent.mkdir(parents=True,exist_ok=True);p.write_bytes(data)
        p=dest/path;source=p.read_bytes();old=before.encode();assert source.count(old)==1,(label,source.count(old));p.write_bytes(source.replace(old,after.encode()))
        lint=subprocess.run([php,'-l',str(p)],capture_output=True,text=True);assert lint.returncode==0,(label,lint.stderr)
        result=subprocess.run([php,str(dest/'tests/showcase-reward-verification-test.php')],capture_output=True,text=True,timeout=25)
        assert result.returncode!=0 and expected in result.stdout+result.stderr,(label,result.returncode,result.stdout,result.stderr)
        print('Detected negative control:',label)
assert all((root/p).read_bytes()==data for p,data in original.items())
positive=subprocess.run([php,str(root/'tests/showcase-reward-verification-test.php')],capture_output=True,text=True,timeout=25)
assert positive.returncode==0,positive.stderr
print(positive.stdout.strip());print(f'PASS {len(cases)} dormant verification negative controls, source unchanged.')
