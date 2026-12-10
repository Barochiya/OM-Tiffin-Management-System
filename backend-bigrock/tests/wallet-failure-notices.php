<?php
declare(strict_types=1);
require __DIR__.'/wallet.php';

$store=new WalletStore();
$customer=str_repeat('a',24);
$id=str_repeat('b',24);
$now=time();
$body='Hello {{1}}, the recharge for INR {{2}} on {{3}} failed. Payment reference {{4}}. {{5}}';
$digest=hash('sha256',$body);
$template=['id'=>OMT\WalletFailureNotices::TEMPLATE_ID,'name'=>OMT\WalletFailureNotices::TEMPLATE,
    'language'=>'en_GB','status'=>'APPROVED','category'=>'UTILITY','parameter_format'=>'POSITIONAL','components'=>[
        ['type'=>'HEADER','format'=>'TEXT','text'=>'Wallet Recharge Failed'],
        ['type'=>'BODY','text'=>$body],
        ['type'=>'FOOTER','text'=>'Automated payment status notification'],
    ]];
check(OMT\WalletFailureNotices::matchesApprovedTemplate($template,$digest),'Reviewed Meta template matches');
foreach ([['id'=>'12345'],['status'=>'PENDING'],['category'=>'MARKETING'],['parameter_format'=>'NAMED']] as $difference) {
    check(!OMT\WalletFailureNotices::matchesApprovedTemplate([...$template,...$difference],$digest),'Provider metadata mismatch blocks delivery');
}
$edited=$template;
$edited['components'][1]['text']='Changed wording. '.$body;
check(!OMT\WalletFailureNotices::matchesApprovedTemplate($edited,$digest),'Edited body requires a new review');
$swapped=strtr($body,['{{3}}'=>'{{4}}','{{4}}'=>'{{3}}']);
$edited['components'][1]['text']=$swapped;
check(!OMT\WalletFailureNotices::matchesApprovedTemplate($edited,hash('sha256',$swapped)),'Unexpected placeholder order blocks delivery');
$settings=['walletFailureNotifications'=>['enabled'=>true,'startsAt'=>$now-3600,'templateId'=>OMT\WalletFailureNotices::TEMPLATE_ID,
    'approvedBodySha256'=>$digest],
    'razorpayWallet'=>['accountId'=>'acc_Fixture','keyId'=>'rzp_live_Fixture','keySecret'=>str_repeat('s',32),
        'webhookSecret'=>str_repeat('w',32),'environment'=>'live']];
$store->put('tiffins',['_id'=>$customer,'phone'=>'9409380470','customerName'=>"Sample\nCustomer"]);
$row=['_id'=>$id,'customer'=>$customer,'gateway'=>'razorpay','gatewayEnvironment'=>'live','gatewayAccountId'=>'acc_Fixture',
    'gatewayOrderId'=>'order_Fixture','status'=>'gateway_pending','amountPaise'=>500,'createdAt'=>gmdate(DATE_ATOM,$now-1800)];
$store->put('wallettopups',$row);
$order=['id'=>'order_Fixture','status'=>'attempted','amount_paid'=>0,'receipt'=>$id,'amount'=>500,'currency'=>'INR',
    'notes'=>['purpose'=>'WALLET_RECHARGE']];
$payment=['id'=>'pay_Fixture','order_id'=>'order_Fixture','currency'=>'INR','amount'=>500,'status'=>'failed',
    'captured'=>false,'created_at'=>$now-1000,'method'=>'upi','international'=>false,'error_step'=>'payment_initiation'];
$attempts=[$payment];
$wallet=new OMT\Wallet($store);
$g=new OMT\RazorpayWallet($store,$wallet,new OMT\WalletTopUps($store,$wallet,$settings),$settings,
    function(string $path)use(&$order,&$attempts):array{
        return $path==='/orders/order_Fixture'?$order:['items'=>$attempts];
    });
$n=new OMT\WalletFailureNotices($store,$settings);
$unreviewed=$settings;
unset($unreviewed['walletFailureNotifications']['approvedBodySha256']);
check(!(new OMT\WalletFailureNotices($store,$unreviewed))->eligibleOrder($row),'No configuration can activate notices before the body is reviewed');
foreach ([['gatewayEnvironment'=>'test'],['pilotAuthorizationId'=>'original-pilot'],['createdAt'=>gmdate(DATE_ATOM,$now-4000)]] as $excluded) {
    $n->queue([...$row,...$excluded],$order,$attempts);
}
check(count($store->events)===0,'Historical and pilot failures are excluded');
$n->queue($row,$order,[[...$payment,'error_step'=>'payment_confirmation']]);
$n->queue($row,$order,[$payment,[...$payment,'id'=>'pay_Wait','status'=>'authorized']]);
$n->queue($row,$order,[[...$payment,'amount'=>499]]);
check(count($store->events)===0,'Pending, mismatched and recently ambiguous attempts remain unnotified');
$n->queue($row,$order,$attempts);
$n->queue($row,$order,[$payment,[...$payment,'id'=>'pay_Repeat']]);
check(count($store->events)===1,'One verified failure intent per wallet order');
$payload=$store->events['wallet-failure:'.$id];
$prepared=$n->prepare($payload,$g);
$values=array_column($prepared['components'][0]['parameters'],'text');
$expectedTime=(new DateTimeImmutable('@'.$payment['created_at']))->setTimezone(new DateTimeZone('Asia/Kolkata'))->format('d M Y, h:i A').' IST';
check($values===['Sample Customer','5.00',$expectedTime,'pay_Fixture',OMT\WalletFailureNotices::guidance('upi',true)]
    && str_contains($values[4],'5 calendar days'),'All five verified domestic payment template variables are ordered correctly');
check(str_contains(OMT\WalletFailureNotices::guidance('card',true),'online card')
    && !str_contains(OMT\WalletFailureNotices::guidance('netbanking',true),'5 calendar')
    && !str_contains(OMT\WalletFailureNotices::guidance('upi',false),'5 calendar')
    && !str_contains(OMT\WalletFailureNotices::guidance(null,false),'refund'),'Method-specific guidance preserves unknowns');
$attempts=[[...$payment,'status'=>'captured','captured'=>true]];
check($n->prepare($payload,$g)===null,'A late capture suppresses a queued failure');
check(count($store->all('wallettransactions'))===0,'A failure notice performs no ledger write');
echo "PASS wallet failure notices: scope, quiet period, method wording, duplicate intent and late capture suppression. Synthetic only.\n";
