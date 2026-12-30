<?php
declare(strict_types=1);

require_once __DIR__.'/xgp-card-meta.php';
require_once __DIR__.'/class.cardkey.php';
require_once __DIR__.'/xgp-card-email.php';
require_once __DIR__.'/xgp-payment-dedupe.php';

// A card's activation, distribution and administrative group are independent.
// Never write an invented status back into the legacy 0/1/2 column.
final class XgpCardAdmin
{
    public const STATES=[
        'stock'=>'库存未发放', 'reserved'=>'活动待领取', 'pending'=>'已绑定待激活',
        'active'=>'已激活', 'expired'=>'已过期', 'disabled'=>'已禁用',
    ];
    public const SOURCES=['manual'=>'手动生成','grant'=>'手动发卡','claim'=>'领取活动','paid'=>'站内购买'];
    private $db;
    private string $sql;
    private bool $sqlite;
    private bool $mail;
    private bool $orders;
    private function table(string $name): string { return $this->db->getTable($name); }

    public function __construct($db)
    {
        $this->db=$db;
        xgpCardMetaEnsure($db);
        $this->sqlite=xgpCardMetaSqlite($db);
        $this->mail=xgpCardMetaTableExists($db,'xgp_mail_buyers');
        $this->orders=xgpCardMetaTableExists($db,'xgp_pay_orders');
        $this->sql=$this->buildQuery();
    }

    private function buildQuery(): string
    {
        $cards=$this->table('card_keys');
        $devices=$this->table('devices');
        $items=$this->table('card_key_batch_items');
        $meta=$this->table('xgp_card_meta');
        $claims=$this->table('xgp_card_claims');
        $sales=$this->table('xgp_card_sales');
        $grants=$this->table('xgp_card_grants');
        $groups=$this->table('xgp_card_groups');
        $hash='SHA2(c.card_key,256)';
        $marker="CHAR_LENGTH(c.card_key)=31 AND c.card_key REGEXP '^IOS[0-9A-F]{28}$'
            AND c.remark REGEXP '^(支付宝订单|一人付订单) [0-9A-F]{32}$'";
        if ($this->sqlite) {
            $this->db->getPdo()->sqliteCreateFunction('ck_digest',static fn($v)=>hash('sha256',(string)$v),1);
            $this->db->getPdo()->sqliteCreateFunction('ck_issued',static fn($k,$r)=>(int)(
                preg_match('/\AIOS[0-9A-F]{28}\z/',(string)$k) &&
                preg_match('/\A(支付宝订单|一人付订单) [0-9A-F]{32}\z/u',(string)$r)),2);
            $hash='ck_digest(c.card_key)';
            $marker='ck_issued(c.card_key,c.remark)=1';
        }
        $joins='';
        $sold="($marker)";
        $mailBuyer=$issuedOrder='NULL';
        if ($this->orders) {
            $orders=$this->table('xgp_pay_orders');
            $joins.=" LEFT JOIN $orders o ON o.card_id=c.id AND (o.card_hash=$hash OR o.card_hash IS NULL)";
            $sold="(o.card_id IS NOT NULL OR $sold)";
            if ($this->mail && xgpCardMetaTableExists($this->db,'xgp_mail_orders')) {
                $owners=$this->table('xgp_mail_orders');
                $joins.=" LEFT JOIN $owners om ON om.order_no=o.order_no AND o.card_hash=$hash AND o.sandbox=0 AND o.plan_id>0 AND o.paid_at IS NOT NULL";
                $mailBuyer='om.buyer';
                $issuedOrder="CASE WHEN o.card_hash=$hash AND o.sandbox=0 AND o.plan_id>0 AND o.paid_at IS NOT NULL THEN o.order_no END";
            }
        }
        // A legacy activity can have multiple rows for the same key. Prefer a
        // completed claim; never multiply the cards or count a reservation twice.
        $activity="NULL AS item_id,NULL AS item_status,NULL AS claim_udid,NULL AS claim_time";
        if (xgpCardMetaTableExists($this->db,'card_key_batch_items')) {
            $joins.=" LEFT JOIN $items i ON i.id=(SELECT j.id FROM $items j WHERE j.card_key=c.card_key
                ORDER BY j.status DESC,j.id DESC LIMIT 1)";
            $activity="i.id AS item_id,i.status AS item_status,COALESCE(NULLIF(i.device_id,''),i.device_uuid) AS claim_udid,i.claim_time";
        }
        $now=$this->db->getPdo()->quote(date('Y-m-d H:i:s'));
        $facts="SELECT c.*,m.disabled_from,m.note,COALESCE(g.id,0) AS group_id,g.name AS group_name,
            q.card_id AS claim_id,q.buyer AS claim_buyer,q.device_id AS claimed_device,q.claimed_at,
            h.buyer AS grant_buyer,h.plan_name AS grant_name,h.issued_at AS grant_time,
            $activity, $mailBuyer AS order_buyer,$issuedOrder AS issued_order,s.buyer AS sale_buyer,
            CASE WHEN s.card_id IS NOT NULL OR $sold THEN 1 ELSE 0 END AS sold,
            d.status AS device_status, d.device_id AS current_device,
            COALESCE(d.expire_time,c.expire_time) AS expires,
            EXISTS (SELECT 1 FROM $devices old WHERE old.card_key=c.card_key) AS has_device
            FROM $cards c
            LEFT JOIN $devices d ON d.device_id=c.bind_device_id AND d.card_key=c.card_key
            LEFT JOIN $claims q ON q.card_id=c.id AND q.card_hash=$hash
            LEFT JOIN $grants h ON h.card_id=c.id AND h.card_hash=$hash
            LEFT JOIN $sales s ON s.card_id=c.id AND s.card_hash=$hash
            LEFT JOIN $meta m ON m.card_id=c.id AND m.card_hash=$hash
            LEFT JOIN $groups g ON g.id=m.group_id $joins";
        $details="SELECT f.*,
            COALESCE(NULLIF(bind_device_id,''),NULLIF(claimed_device,''),NULLIF(claim_udid,'')) AS udid,
            COALESCE(claimed_at,claim_time) AS received,
            CASE WHEN sold=1 THEN 'paid' WHEN grant_buyer IS NOT NULL THEN 'grant' WHEN claim_id IS NOT NULL OR item_id IS NOT NULL THEN 'claim' ELSE 'manual' END AS source,
            CASE WHEN status=1 OR use_time IS NOT NULL OR has_device=1 THEN 1 ELSE 0 END AS activated,
            CASE WHEN claim_id IS NOT NULL OR item_status=1 OR claim_time IS NOT NULL THEN 1 ELSE 0 END AS claimed
            FROM ($facts) f";
        return "SELECT a.*,
            CASE WHEN status=2 THEN 'disabled'
                 WHEN activated=1 AND (device_status=2 OR (expires IS NOT NULL AND expires<=$now)) THEN 'expired'
                 WHEN activated=1 THEN 'active'
                 WHEN grant_buyer IS NOT NULL OR claimed=1 OR sold=1 OR udid IS NOT NULL OR expires IS NOT NULL THEN 'pending'
                 WHEN item_id IS NOT NULL THEN 'reserved'
                 ELSE 'stock' END AS state,
            CASE WHEN source='manual' AND activated=0 AND udid IS NULL AND expires IS NULL
                AND status IN (0,2) THEN 1 ELSE 0 END AS unused
            FROM ($details) a";
    }

    public function groups(): array
    {
        $groups=$this->table('xgp_card_groups');
        $meta=$this->table('xgp_card_meta');
        $cards=$this->table('card_keys');
        $hash=$this->sqlite?'ck_digest(c.card_key)':'SHA2(c.card_key,256)';
        return $this->db->fetchAll("SELECT g.id,g.name,COUNT(c.id) AS total FROM $groups g
            LEFT JOIN $meta m ON m.group_id=g.id LEFT JOIN $cards c ON c.id=m.card_id AND m.card_hash=$hash
            GROUP BY g.id,g.name ORDER BY g.id");
    }

    public static function filters(array $request): array
    {
        $text=static fn($key)=>is_string($request[$key]??null)?trim($request[$key]):'';
        $status=$text('status');
        $status=['0'=>'stock','1'=>'active','2'=>'disabled'][$status]??$status;
        $size=(int)$text('limit');
        preg_match('/\A.{0,255}/us',$text('keyword'),$keyword);
        return ['status'=>isset(self::STATES[$status])?$status:'',
                'group'=>preg_match('/\A\d{1,10}\z/',$text('group'))?$text('group'):'',
                'source'=>isset(self::SOURCES[$text('source')])?$text('source'):'',
                'keyword'=>$keyword[0]??'',
                'limit'=>in_array($size,[20,50,100,150,200],true)?$size:20];
    }

    private function where(array $filters, bool $status=true): array
    {
        $conditions=['1=1']; $args=[];
        foreach (['group'=>'group_id','source'=>'source','status'=>'state'] as $key=>$col) {
            if ($filters[$key]==='' || (!$status && $key==='status')) continue;
            $conditions[]=$key==='group'?'group_id=CAST(? AS UNSIGNED)':"$col=?";
            $args[]=$key==='group'?(int)$filters[$key]:$filters[$key];
        }
        $q=$filters['keyword'];
        if ($q!=='') {
            $like='%'.strtr($q,['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
            $search=[];
            foreach (['card_key','udid','remark','note','group_name'] as $field) {
                $search[]="$field LIKE ? ESCAPE '!'";
                $args[]=$like;
            }
            if ($this->mail && str_contains($q,'@')) {
                try {
                    $buyer=xgpMailHash(xgpSmtpNormalizeEmail($q));
                    $search[]='claim_buyer=? OR order_buyer=? OR sale_buyer=? OR grant_buyer=?';
                    $args[]=$buyer; $args[]=$buyer; $args[]=$buyer; $args[]=$buyer;
                } catch (InvalidArgumentException | RuntimeException $e) {
                    // Partial email search would require decrypting every address.
                }
            }
            $conditions[]='('.implode(' OR ',$search).')';
        }
        return [implode(' AND ',$conditions),$args];
    }

    public function listing(array $filters,int $page): array
    {
        [$where,$args]=$this->where($filters,false);
        $counts=array_fill_keys(array_keys(self::STATES),0);
        foreach ($this->db->fetchAll("SELECT state,COUNT(*) AS n FROM ($this->sql) r WHERE $where GROUP BY state",$args) as $row) {
            $counts[$row['state']]=(int)$row['n'];
        }
        $counts['']=array_sum($counts);
        $total=$counts[$filters['status']];
        $limit=$filters['limit'];
        $pages=max(1,(int)ceil($total/$limit));
        $page=min(max(1,$page),$pages);
        $offset=($page-1)*$limit;
        [$where,$args]=$this->where($filters);
        $rows=$this->db->fetchAll("SELECT * FROM ($this->sql) r WHERE $where ORDER BY id DESC LIMIT $limit OFFSET $offset",$args);
        $this->decorate($rows);
        return compact('counts','page','pages','total','rows');
    }

    private function decorate(array &$rows): void
    {
        if (!$rows) return;
        $emails=$this->emails($rows);
        foreach ($rows as &$r) {
            $r['email']=$emails[$r['id']]??'';
            $r['edit_note']=$r['note']??($r['sold']?'':(string)$r['remark']);
            $r['version']=self::version($r);
        }
        unset($r);
    }

    // Decrypt only this page's addresses. A payment needs the original order
    // proof as well as the buyer key and card digest. Never match by UDID.
    private function emails(array $rows): array
    {
        if (!$this->mail) return [];
        $buyers=$this->table('xgp_mail_buyers');
        $byBuyer=[]; $orderIds=[];
        foreach ($rows as $row) {
            if ($row['order_buyer']) $orderIds[$row['id']]=$row['order_buyer'];
            elseif ($row['sale_buyer']) $byBuyer[$row['sale_buyer']][]=$row['id'];
            elseif ($row['source']==='grant') $byBuyer[$row['grant_buyer']][]=$row['id'];
            elseif (!$row['sold'] && $row['claim_buyer']) $byBuyer[$row['claim_buyer']][]=$row['id'];
        }
        if ($orderIds) {
            $orders=$this->table('xgp_pay_orders');
            $owners=$this->table('xgp_mail_orders');
            $marks=implode(',',array_fill(0,count($orderIds),'?'));
            $sql="SELECT o.card_id,o.order_no,o.token_hash,m.buyer,m.proof FROM $orders o
                JOIN $owners m ON m.order_no=o.order_no WHERE o.card_id IN ($marks)";
            foreach ($this->db->fetchAll($sql,array_keys($orderIds)) as $o) {
                $id=$o['card_id']; $no=$o['order_no']; $buyer=$o['buyer'];
                if ($orderIds[$id]!==$buyer || !preg_match('/\A[0-9A-F]{32}\z/',(string)$no)) continue;
                try {
                    $token=xgpMailOpen("proof:$no:$buyer",(string)$o['proof']);
                    if (hash_equals((string)$o['token_hash'],hash('sha256',$token))) $byBuyer[$buyer][]=$id;
                } catch (RuntimeException | InvalidArgumentException $e) { continue; }
            }
        }
        if (!$byBuyer) return [];
        $marks=implode(',',array_fill(0,count($byBuyer),'?'));
        $emails=[];
        foreach ($this->db->fetchAll("SELECT buyer,address FROM $buyers WHERE buyer IN ($marks)",array_keys($byBuyer)) as $r) {
            $buyer=$r['buyer'];
            try {
                $email=xgpSmtpNormalizeEmail(xgpMailOpen("address:$buyer",(string)$r['address']));
                if (hash_equals($buyer,xgpMailHash($email))) {
                    foreach ($byBuyer[$buyer] as $id) $emails[$id]=$email;
                }
            } catch (RuntimeException | InvalidArgumentException $e) { continue; }
        }
        return $emails;
    }

    private static function version(array $row): string
    {
        $fields=['id','card_key','card_type','expire_days','status','udid','received','group_id','note','remark',
            'disabled_from','claim_id','item_id','use_time','expires','state','source','unused','has_device','claim_buyer','order_buyer','sale_buyer','issued_order','grant_buyer','grant_name','grant_time'];
        return hash('sha256',serialize(array_intersect_key($row,array_flip($fields))));
    }

    private static function text(array $in,string $key,int $max): string
    {
        $str=$in[$key]??null;
        if (!is_string($str) || !preg_match('/\A[^\x00-\x1F]{0,'.$max.'}\z/u',$str)) {
            throw new InvalidArgumentException('请检查文字格式和长度。');
        }
        return trim($str);
    }

    private static function number($v,int $lo,int $hi): int
    {
        if (!is_scalar($v) || !preg_match('/\A(?:0|[1-9]\d{0,9})\z/',(string)$v) || $v<$lo || $v>$hi) {
            throw new InvalidArgumentException('请检查所填数值。');
        }
        return (int)$v;
    }

    private static function term(array $in): array
    {
        return CardKey::term($in['type']??null, $in['expire_days']??null);
    }

    public function generate(array $input): array
    {
        $count=self::number($input['count']??null,1,1000);
        $group=self::number($input['group_id']??0,0,4294967295);
        $term=self::term($input);
        $prefix=strtoupper(self::text($input,'prefix',32));
        $len=defined('CARD_KEY_LENGTH')?(int)CARD_KEY_LENGTH:16;
        if (($prefix!=='' && !preg_match('/\A[A-Z0-9_-]+\z/',$prefix)) || strlen($prefix)+$len>32) {
            throw new InvalidArgumentException('前缀限字母、数字、短横线、下划线，含随机部分最多 32 位。');
        }
        $result=(new CardKey())->batchGenerate($count,$term['card_type'],$term['expire_days'],self::text($input,'remark',255),$prefix,$group);
        if (!$result['success'] || !$result['keys']) throw new InvalidArgumentException('未生成卡密，请检查分组是否仍存在、前缀与卡密总长度是否符合要求。');
        return $result['keys'];
    }

    public function changeGroup(string $action,array $input): string
    {
        $db=$this->db;
        $name=$action==='group_remove'?'':self::text($input,'name',40);
        if ($action!=='group_remove' && ($name==='' || $name==='未分组')) throw new InvalidArgumentException('请输入有效的分组名称。');
        $id=$action==='group_add'?0:self::number($input['group_id']??null,1,4294967295);
        $groups=$this->table('xgp_card_groups');
        $db->beginTransaction();
        try {
            if ($id) {
                xgpCardLockGroup($db,$id);
                $old=$db->fetch("SELECT name FROM $groups WHERE id=?",[$id]);
                if (($input['original']??null)!==$old['name']) throw new InvalidArgumentException('分组已更改，请刷新后再操作。');
            }
            if ($action==='group_remove') {
                if (($input['confirm']??'')!=='yes') throw new InvalidArgumentException('请先确认移除分组。');
                $db->update('xgp_card_meta',['group_id'=>0],'group_id=?',[$id]);
                $db->delete('xgp_card_groups','id=?',[$id]);
                $msg='分组已移除，原卡密回到未分组。';
            } else {
                if ($db->fetch("SELECT id FROM $groups WHERE name=? AND id<>?",[$name,$id])) throw new InvalidArgumentException('已存在同名分组。');
                if ($action==='group_add') {
                    $db->insert('xgp_card_groups',['name'=>$name]);
                    $msg='已创建分组。';
                } elseif ($action==='group_rename') {
                    $db->update('xgp_card_groups',['name'=>$name],'id=?',[$id]);
                    $msg='分组已重命名。';
                } else throw new InvalidArgumentException('未知分组操作。');
            }
            $db->commit();
            return $msg;
        } catch (Throwable $e) {
            $db->rollback();
            throw $e;
        }
    }

    private function selection(array $input,bool $lock): array
    {
        $sel=$input['selection']??null;
        if (!is_array($sel) || !$sel || count($sel)>200) throw new InvalidArgumentException('请选择本页 1 至 200 张卡密。');
        $ids=[];
        foreach ($sel as $id=>$version) {
            $ids[]=self::number($id,1,4294967295);
            if (!is_string($version) || strlen($version)!==64) throw new InvalidArgumentException('选择无效。');
        }
        sort($ids,SORT_NUMERIC);
        $marks=implode(',',array_fill(0,count($ids),'?'));
        if ($lock && !$this->sqlite) {
            $this->db->fetchAll('SELECT id FROM '.$this->table('card_keys')." WHERE id IN ($marks) ORDER BY id FOR UPDATE",$ids);
        }
        $rows=$this->db->fetchAll("SELECT * FROM ($this->sql) r WHERE id IN ($marks) ORDER BY id",$ids);
        $changed='所选卡密已变化，请刷新后重新选择。本次没有修改任何卡密。';
        if (count($rows)!==count($ids)) throw new InvalidArgumentException($changed);
        foreach ($rows as $row) {
            if (!hash_equals(self::version($row),$sel[$row['id']])) throw new InvalidArgumentException($changed);
        }
        return $rows;
    }

    public function lockedGrant(int $id,string $version): array
    {
        if (!$this->db->getPdo()->inTransaction()) throw new LogicException('补发前须先锁定卡密。');
        $row=$this->selection(['selection'=>[$id=>$version]],true)[0];
        if ($row['source']!=='grant' || !in_array($row['state'],['pending','active'],true)) {
            throw new InvalidArgumentException('只能补发待激活或已激活的手动发卡。');
        }
        return $row;
    }

    private function erase(array $rows,array $input): string
    {
        $db=$this->db;
        $related=false;
        foreach ($rows as $r) {
            if (!$r['unused']) $related=true;
        }
        if ($related && ($input['ack_related']??'')!=='yes') {
            throw new InvalidArgumentException('请先核对订单、领取、手动发卡与设备影响，再确认永久删除。');
        }
        $keys=array_column($rows,'card_key');
        $ids=array_column($rows,'id');
        $n=count($rows);
        $marks=implode(',',array_fill(0,$n,'?'));
        $lock=$this->sqlite?'':' FOR UPDATE';
        // Remove the reservation and its use of the event limit. Recount
        // inside the same transaction: a failed delete cannot free more stock.
        if (xgpCardMetaTableExists($db,'card_key_batch_items')) {
            $items=$this->table('card_key_batch_items');
            $batches=$this->table('card_key_batches');
            $links=$db->fetchAll("SELECT batch_id FROM $items WHERE card_key IN ($marks) ORDER BY batch_id".$lock,$keys);
            $db->delete('card_key_batch_items',"card_key IN ($marks)",$keys);
            foreach (array_unique(array_column($links,'batch_id')) as $batchId) {
                $db->fetch("SELECT id FROM $batches WHERE id=?".$lock,[$batchId]);
                $counts=$db->fetchAll("SELECT status FROM $items WHERE batch_id=?".$lock,[$batchId]);
                $db->update('card_key_batches',[
                    'total_count'=>count($counts),'used_count'=>count(array_filter($counts,static fn($x)=>(int)$x['status']===1)),
                    'update_time'=>date('Y-m-d H:i:s')
                ],'id=?',[$batchId]);
            }
        }
        // The device has its own lifetime. Unlink the key, not the device;
        // leave order settlement intact, so a paid order cannot issue twice.
        $db->update('devices',['card_key'=>null],"card_key IN ($marks)",$keys);
        foreach ($rows as $r) {
            if ($r['grant_buyer']) xgpCardEmailRetireJobs($db,'grant',xgpGrantRef($r));
        }
        // Do not let deleting a manual replacement make its original order eligible again.
        if (xgpPaymentDedupeExists($db,true) && xgpPaymentDedupeExists($db)) {
            $grants=$this->table('xgp_card_grants');
            $spent=$this->table('xgp_pay_dedupe');
            $insert=$this->sqlite?'INSERT OR IGNORE':'INSERT IGNORE';
            foreach ($db->fetchAll("SELECT request_id FROM $grants WHERE card_id IN ($marks)".$lock,$ids) as $grant) {
                $db->getPdo()->prepare("$insert INTO $spent(digest) VALUES (?)")
                    ->execute([xgpPaymentDedupeDigest('grant',0,hash('sha256',$grant['request_id']))]);
            }
        }
        foreach (['xgp_card_grants','xgp_card_claims','xgp_card_sales','xgp_card_meta'] as $table) {
            $db->delete($table,"card_id IN ($marks)",$ids);
        }
        if (xgpCardMetaTableExists($db,'api_logs')) {
            $db->update('api_logs',['card_key'=>''],"card_key IN ($marks)",$keys);
        }
        if ($db->delete('card_keys',"id IN ($marks)",$ids)!==$n) throw new RuntimeException('卡密状态已变化。');
        return "已永久删除 {$n} 张卡密。";
    }

    public function mutate(string $action,array $input): string
    {
        $db=$this->db;
        if ($action==='delete' && xgpPaymentDedupeExists($db,true) && !xgpPaymentDedupeExists($db)) {
            xgpPaymentDedupeEnsure($db);
        }
        $labels=['edit'=>'修改','disable'=>'禁用','enable'=>'恢复','delete'=>'删除'];
        if (!isset($labels[$action])) throw new InvalidArgumentException('未知卡密操作。');
        if ($action!=='edit' && ($input['confirm']??'')!=='yes') throw new InvalidArgumentException('请确认本次操作。');
        $group=$note=$term=$mail=null;
        if ($action==='edit') {
            if (isset($input['set_group'])) $group=self::number($input['group_id']??null,0,4294967295);
            if (isset($input['set_note'])) $note=self::text($input,'note',255);
            if (isset($input['set_term'])) $term=self::term($input);
            if (isset($input['set_email'])) {
                if (($input['ack_email']??'')!=='yes') throw new InvalidArgumentException('请先确认邮箱改绑影响。');
                $mail=xgpSmtpNormalizeEmail(self::text($input,'card_email',254));
            }
            if ($group===null && $note===null && $term===null && $mail===null) throw new InvalidArgumentException('请勾选需要修改的字段。');
        }
        $db->beginTransaction();
        try {
            if ($group) xgpCardLockGroup($db,$group);
            $rows=$this->selection($input,true);
            if ($mail!==null) {
                if (count($rows)!==1) throw new InvalidArgumentException('邮箱仅能逐张修改。');
                xgpCardEmailMove($db,$rows[0],$mail);
            }
            if ($action==='delete') {
                $message=$this->erase($rows,$input);
                $db->commit();
                return $message;
            }
            $meta=$this->table('xgp_card_meta');
            $skipped=0;
            foreach ($rows as $r) {
                $id=$r['id'];
                $card=[]; $data=[];
                if ($action==='disable') {
                    if ((int)$r['status']===2 || $r['state']==='reserved') { ++$skipped; continue; }
                    $data['disabled_from']=(int)$r['status'];
                    $card['status']=2;
                } elseif ($action==='enable') {
                    if ((int)$r['status']!==2 || $r['disabled_from']===null) { ++$skipped; continue; }
                    $card['status']=(int)$r['disabled_from'];
                    $data['disabled_from']=null;
                } else {
                    if ($group!==null) $data['group_id']=$group;
                    if ($note!==null) {
                        // Preserve payment issuance markers even on installations
                        // where the optional payment module is temporarily absent.
                        if ($r['sold'] || $r['grant_buyer']) $data['note']=$note;
                        else $card['remark']=$note;
                    }
                    if ($term!==null) {
                        if (!$r['unused']) throw new InvalidArgumentException('只有未发放库存可修改类型和有效期。未保存本次修改。');
                        $card+=$term;
                    }
                }
                if ($card) $db->update('card_keys',$card,'id=?',[$id]);
                if ($data) {
                    $hash=hash('sha256',$r['card_key']);
                    $existing=$db->fetch("SELECT card_hash FROM $meta WHERE card_id=?",[$id]);
                    if (!$existing) $db->insert('xgp_card_meta',['card_id'=>$id,'card_hash'=>$hash]+$data);
                    elseif (hash_equals($existing['card_hash'],$hash)) $db->update('xgp_card_meta',$data,'card_id=?',[$id]);
                    else throw new InvalidArgumentException('卡密记录发生变化，未保存本次修改。');
                }
            }
            $db->commit();
            $n=count($rows)-$skipped;
            if ($mail!==null) return '已修改卡密邮箱。新邮箱验证后可查找该记录，未自动发信。';
            return "已{$labels[$action]} {$n} 张卡密。".($skipped?"另有 {$skipped} 张不符合条件，已保留。":'');
        } catch (Throwable $e) {
            $db->rollback();
            throw $e;
        }
    }

    public function export(array $input,array $filters): void
    {
        $scope=$input['scope']??'';
        if (!in_array($scope,['all','stock','active','filtered','selected'],true)) throw new InvalidArgumentException('请选择导出范围。');
        $selected=$scope==='selected'?$this->selection($input,false):null;
        if ($scope!=='filtered') $filters=self::filters(['status'=>$scope]);
        [$where,$args]=$this->where($filters);
        $txt=($input['format']??null)==='txt';
        $out=fopen('php://output','wb');
        header('Content-Type: '.($txt?'text/plain':'text/csv').'; charset=utf-8');
        header('Content-Disposition: attachment; filename=card_keys_'.date('Ymd_His').($txt?'.txt':'.csv'));
        if (!$txt) {
            fwrite($out,"\xEF\xBB\xBF");
            fputcsv($out,['卡密','类型','有效期(天)','状态','来源','分组','设备 UDID','创建时间','领取时间','激活时间','到期时间','备注','原订单标记','手动发卡套餐','手动发卡时间'],',','"','');
        }
        $last=4294967296;
        do {
            $rows=$selected??$this->db->fetchAll("SELECT * FROM ($this->sql) r WHERE id<? AND $where ORDER BY id DESC LIMIT 500",array_merge([$last],$args));
            foreach ($rows as $r) {
                $last=(int)$r['id'];
                if ($txt) { fwrite($out,$r['card_key']."\n"); continue; }
                $values=[$r['card_key'],CardKey::getTypeName($r['card_type']),$r['expire_days'],self::STATES[$r['state']],
                    self::SOURCES[$r['source']],$r['group_name']??'未分组',$r['udid'],$r['create_time'],$r['received'],$r['use_time'],
                    $r['expires'],$r['note']??($r['sold']?'':$r['remark']),$r['sold']?$r['remark']:'',$r['grant_name'],$r['grant_time']];
                foreach ($values as &$v) {
                    $v=(string)$v;
                    if (preg_match('/^\s*[=+@-]|^[\t\r\n]/',$v)) $v="'".$v;
                }
                unset($v);
                fputcsv($out,$values,',','"','');
            }
        } while ($selected===null && count($rows)===500);
        fclose($out);
    }
}
