<?php
declare(strict_types=1);
function xgpAffHtml(mixed $value):string{return htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function xgpAffSearchForm(string $file,string $tab,array $filters,array $options=[]):void {
    $h='xgpAffHtml';$f=$filters+['q'=>'','status'=>'','agent'=>'','channel'=>'','from'=>'','to'=>''];
    echo '<form method="get" action="'.$h($file).'" class="affiliate-search" data-search-scope="'.$h($tab).'" role="search"><input type="hidden" name="tab" value="'.$h($tab).'">';
    foreach(($options['carry']??[]) as $key=>$value)if(in_array($key,['origin_tab','back'],true)&&is_string($value))echo '<input type="hidden" name="'.$h($key).'" value="'.$h($value).'">';
    echo '<label class="search-keyword">搜索<input type="search" name="q" value="'.$h($f['q']).'" maxlength="254" placeholder="'.$h($options['placeholder']??'输入关键词').'" autocomplete="off"></label>';
    if(!empty($options['states'])){
        echo '<label>状态<select name="status"><option value="">全部状态</option>';
        foreach($options['states'] as $value=>$label)echo '<option value="'.$h($value).'" '.($f['status']===$value?'selected':'').'>'.$h($label).'</option>';
        echo '</select></label>';
    }
    if(isset($options['agents'])){
        if($tab==='rules')echo '<input type="hidden" name="history" value="1">';
        $fieldId='agent-filter-'.$h($tab);
        echo '<div class="agent-choice"><label for="'.$fieldId.'">推广员</label><select id="'.$fieldId.'" name="agent" data-agent-picker="filter"><option value="">全部推广员</option>';
        if($f['agent']!==''&&!isset($options['agents'][$f['agent']]))echo '<option selected value="'.$h($f['agent']).'">'.$h($f['agent']).'</option>';
        foreach($options['agents'] as $agent){
            $state=match($agent['state']??'active'){'disabled'=>' · 已停用','deleted'=>' · 已归档',default=>''};
            echo '<option value="'.$h($agent['id']).'" data-login="'.$h($agent['login']??'').'" data-state="'.$h($agent['state']??'active').'" '.($f['agent']===$agent['id']?'selected':'').'>'.$h($agent['label'].'（'.$agent['code'].'）'.$state).'</option>';
        }
        echo '</select></div>';
    }
    if(!empty($options['channels'])){
        echo '<label>提现渠道<select name="channel"><option value="">全部渠道</option>';
        foreach(['alipay'=>'支付宝','wechat'=>'微信','legacy'=>'旧版收款资料'] as $value=>$label)echo '<option value="'.$value.'" '.($f['channel']===$value?'selected':'').'>'.$label.'</option>';
        echo '</select></label>';
    }
    if(($options['dates']??true))foreach(['from'=>'开始日期','to'=>'结束日期'] as $key=>$label)echo '<label>'.$label.'<input type="date" name="'.$key.'" value="'.$h($f[$key]).'"></label>';
    echo '<div class="search-actions"><button>搜索</button><a class="search-reset" href="'.$h(xgpAffQueryUrl($file,['tab'=>$tab])).'">清空筛选</a></div></form>';
}
function xgpAffPagination(string $file,string $tab,array $filters,array $listing):void {
    $h='xgpAffHtml';$page=(int)$listing['page'];$pages=(int)$listing['pages'];
    echo '<nav class="pagination" aria-label="搜索结果分页"><a href="'.$h(xgpAffQueryUrl($file,$filters,['tab'=>$tab,'page'=>max(1,$page-1)])).'" '.($page<=1?'aria-disabled="true" tabindex="-1"':'').'>← 上一页</a><span>共 '.(int)$listing['total'].' 条 · '.$page.' / '.$pages.' 页</span><a href="'.$h(xgpAffQueryUrl($file,$filters,['tab'=>$tab,'page'=>min($pages,$page+1)])).'" '.($page>=$pages?'aria-disabled="true" tabindex="-1"':'').'>下一页 →</a></nav>';
}
function xgpAffSupportMarkup(array $agent,array $page):string {
    $h='xgpAffHtml';
    $html='<div class="support-heading"><h3>'.$h($agent['label']).' · 售后订单明细</h3><button type="button" class="support-close" data-support-close>收起并返回</button></div>';
    if(!$page['rows'])$html.='<p class="support-empty">该推广员暂无已付款订单。</p>';
    else {
        $html.='<div class="table-scroll"><table class="orders-table order-grid"><thead><tr><th>订单号</th><th>商品</th><th>下单邮箱</th><th>当前邮箱</th><th>实收</th><th>净佣金</th><th>状态</th><th>设备 UDID</th></tr></thead><tbody>';
        foreach($page['rows'] as $row){
            $values=[$row['order_no'],$row['product'],$row['email'],$row['current_email'],'¥'.xgpPayMoney($row['paid_cents']),'¥'.xgpPayMoney($row['net_commission']),xgpAffOrderLabels(true)[$row['display_state']]??'处理中',$row['udids']?implode(' / ',$row['udids']):'未绑定设备'];
            $html.='<tr>';foreach($values as $value)$html.='<td>'.$h($value).'</td>';$html.='</tr>';
        }
        $html.='</tbody></table></div>';
    }
    $current=(int)$page['page'];$pages=(int)$page['pages'];
    $html.='<div class="support-pagination"><button type="button" data-support-page="'.max(1,$current-1).'" '.($current<=1?'disabled':'').'>上一页</button><span>共 '.(int)$page['total'].' 条 · '.$current.' / '.$pages.' 页</span><button type="button" data-support-page="'.min($pages,$current+1).'" '.($current>=$pages?'disabled':'').'>下一页</button></div>';
    return $html;
}
function xgpAffPayoutCells(array $row,string $file):void {
    $plain=xgpMailOpen('aff-destination:'.$row['id'],$row['destination']);$meta=xgpAffPayoutDetails($plain);$h='xgpAffHtml';
    if(!$meta){echo '<td>旧版资料</td><td>—</td><td><details class="receipt-details"><summary>查看资料</summary><pre>'.$h($plain).'</pre></details></td>';return;}
    echo '<td>'.($meta['channel']==='alipay'?'支付宝':'微信').'</td><td>'.$h($meta['real_name']).'</td><td>';
    if($meta['channel']==='alipay')echo $h($meta['account']);
    else echo '<details class="receipt-details"><summary>查看收款码</summary><img class="payout-receipt" loading="lazy" src="'.$h($file.'?receipt='.rawurlencode($row['id'])).'" alt="本次提现的微信收款码" width="200" height="200"></details>';
    echo '</td>';
}
function xgpAffPayoutView(array $row,string $file):void {
    $plain=xgpMailOpen('aff-destination:'.$row['id'],$row['destination']);$meta=xgpAffPayoutDetails($plain);$h='xgpAffHtml';
    if(!$meta){echo '<p class="help-text">旧版收款资料</p><pre>'.$h($plain).'</pre>';return;}
    echo '<dl class="payout-details"><div><dt>提现渠道</dt><dd>'.($meta['channel']==='alipay'?'支付宝':'微信').'</dd></div><div><dt>真实姓名</dt><dd>'.$h($meta['real_name']).'</dd></div>';
    if($meta['channel']==='alipay')echo '<div><dt>支付宝账号</dt><dd>'.$h($meta['account']).'</dd></div>';
    echo '</dl>';
    if($meta['channel']==='wechat')echo '<details class="receipt-details"><summary>查看微信收款码</summary><img class="payout-receipt" loading="lazy" src="'.$h($file.'?receipt='.rawurlencode($row['id'])).'" alt="本次提现申请保存的微信收款码" width="240" height="240"><p class="help-text">请核对收款人姓名与收款码，图片仅限申请人与站长查看。</p></details>';
}
