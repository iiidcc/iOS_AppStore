<?php
declare(strict_types=1);
function xgpAffReceiptImage(string $bytes):string {
    if(!extension_loaded('gd')||!extension_loaded('fileinfo'))throw new XgpAffiliateInput('收款码上传暂不可用，请联系站长启用 GD 与 Fileinfo。');
    if(strlen($bytes)<32||strlen($bytes)>2097152)throw new XgpAffiliateInput('收款码图片须小于 2 MB。');
    $png=str_starts_with($bytes,"\x89PNG\r\n\x1a\n");$jpeg=str_starts_with($bytes,"\xFF\xD8\xFF");
    if(!$png&&!$jpeg)throw new XgpAffiliateInput('仅支持 PNG 或 JPEG 收款码图片。');
    try {
        $mime=(new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        $size=@getimagesizefromstring($bytes);
    } catch(Throwable $e){throw new XgpAffiliateInput('收款码图片无法识别。');}
    if(!$size||!in_array($mime,['image/png','image/jpeg'],true)||!in_array($size[2],[IMAGETYPE_PNG,IMAGETYPE_JPEG],true)||($png&&$size[2]!==IMAGETYPE_PNG)||($jpeg&&$size[2]!==IMAGETYPE_JPEG))throw new XgpAffiliateInput('收款码图片格式不匹配。');
    if($size[0]<64||$size[1]<64||$size[0]>2048||$size[1]>2048)throw new XgpAffiliateInput('收款码长宽须在 64 至 2048 像素之间。');
    $level=ob_get_level();
    try {
        $image=@imagecreatefromstring($bytes);
        if(!$image)throw new RuntimeException('decode');
        // Decode and encode pixels only. Names, metadata and trailing bytes are discarded.
        ob_start();$ok=imagepng($image,null,8);$clean=ob_get_clean();unset($image);
        if(!$ok||!is_string($clean)||strlen($clean)>524288)throw new RuntimeException('size');
        return $clean;
    } catch(Throwable $e){while(ob_get_level()>$level)ob_end_clean();throw new XgpAffiliateInput('收款码图片处理失败，请使用清晰且小于 512 KB 的简洁收款码。');}
}
function xgpAffUploadedReceipt(array $file):string {
    if(($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK||!is_string($file['tmp_name']??null)||!is_string($file['name']??null)||!is_uploaded_file($file['tmp_name']))throw new XgpAffiliateInput('请重新上传微信收款码。');
    if(!in_array(strtolower(pathinfo($file['name'],PATHINFO_EXTENSION)),['png','jpg','jpeg'],true))throw new XgpAffiliateInput('收款码文件只接受 .png、.jpg 或 .jpeg。');
    $size=filesize($file['tmp_name']);
    if($size===false||$size<32||$size>2097152)throw new XgpAffiliateInput('收款码图片须小于 2 MB。');
    $bytes=file_get_contents($file['tmp_name']);
    if($bytes===false)throw new XgpAffiliateInput('收款码上传失败，请重试。');
    return xgpAffReceiptImage($bytes);
}
function xgpAffPayoutDestination(string $channel,string $name,string $account,string $image=''):string {
    $name=trim($name);$account=trim($account);
    if(!in_array($channel,['alipay','wechat'],true)||!preg_match('/\A[\p{L}\p{M} .\x{00b7}\x{2022}\x{0027}-]{2,80}\z/u',$name)||strlen($name)>240)throw new XgpAffiliateInput('请选择提现渠道并填写收款人真实姓名。');
    if($channel==='alipay') {
        if(strlen($account)>120||(!filter_var($account,FILTER_VALIDATE_EMAIL)&&!preg_match('/\A\+?[0-9]{6,20}\z/',$account)))throw new XgpAffiliateInput('请填写支付宝账号（邮箱或手机号）。');
        if($image!=='')throw new XgpAffiliateInput('支付宝提现无需上传收款码。');
        $account=strtolower($account);
    } else {
        if($image===''||!str_starts_with($image,"\x89PNG\r\n\x1a\n")||strlen($image)>524288)throw new XgpAffiliateInput('微信提现必须上传有效收款码。');
        $account='';
    }
    return json_encode(['version'=>1,'channel'=>$channel,'real_name'=>$name,'account'=>$account,'qr_sha256'=>$image===''?'':hash('sha256',$image)],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
}
function xgpAffPayoutDetails(string $destination):?array {
    try {$data=json_decode($destination,true,8,JSON_THROW_ON_ERROR);}catch(Throwable $e){return null;}
    if(!is_array($data)||($data['version']??null)!==1)return null;
    foreach(['channel','real_name','account','qr_sha256'] as $key)if(!is_string($data[$key]??null))throw new RuntimeException('收款资料快照无效。');
    if(!in_array($data['channel'],['alipay','wechat'],true))throw new RuntimeException('收款渠道快照无效。');
    return $data;
}
function xgpAffSubmitWithdrawal($db,string $id,int $cents,string $channel,string $name,string $account,?array $file,string $request):string {
    $cfg=xgpAffSettings($db);
    if(!in_array($channel,['alipay','wechat'],true)||empty($cfg['payout_'.$channel])||!$cfg['withdraw'])throw new XgpAffiliateInput('所选提现渠道已关闭，请重新选择。');
    $image=$channel==='wechat'?xgpAffUploadedReceipt($file??[]):'';
    if($channel==='alipay'&&($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE)throw new XgpAffiliateInput('支付宝提现无需上传收款码。');
    $destination=xgpAffPayoutDestination($channel,$name,$account,$image);
    return xgpAffWithdraw($db,$id,$cents,$destination,$request,$image);
}
function xgpAffReceipt($db,string $id,?string $owner,string $actor):string {
    if(!preg_match('/\A[0-9a-f]{32}\z/',$id)||$owner==='')throw new XgpAffiliateInput('收款码不存在。');
    $w=xgpAffTable($db,'withdrawals');$p=xgpAffTable($db,'payouts');$args=[$id];
    $scope='';if($owner!==null){$scope=' AND w.agent_id=?';$args[]=$owner;}
    $row=xgpAffSql($db,"SELECT p.image,w.destination FROM $w w JOIN $p p ON p.id=w.id WHERE w.id=? AND p.channel='wechat'$scope",$args)->fetch();
    if(!$row||$row['image']==='')throw new XgpAffiliateInput('收款码不存在。');
    $bytes=xgpMailOpen('aff-receipt:'.$id,$row['image']);
    $snapshot=xgpAffPayoutDetails(xgpMailOpen('aff-destination:'.$id,$row['destination']));
    if(!$snapshot||!str_starts_with($bytes,"\x89PNG\r\n\x1a\n")||!hash_equals($snapshot['qr_sha256'],hash('sha256',$bytes)))throw new RuntimeException('收款码快照校验失败。');
    xgpAffAudit($db,$actor,'receipt_view',$id);
    return $bytes;
}
function xgpAffSendReceipt(string $bytes):never {
    header('Content-Type: image/png');header('Content-Length: '.strlen($bytes));
    header('Cache-Control: private, no-store, max-age=0');header('X-Content-Type-Options: nosniff');
    header('Cross-Origin-Resource-Policy: same-origin');header("Content-Security-Policy: default-src 'none'; sandbox");
    echo $bytes;exit;
}
