  <?php
/**
 * Plugin Name: AgroEpecas Collector
 * Plugin URI:  https://membros.agroepecas.com.br
 * Description: Pesquisa de pecas agricolas nas fontes cadastradas - sem API, gratuito.
 * Version:     8.0.0
 * Author:      AgroEpecas
 * Text Domain: agroepecas-collector
 */
if(!defined('ABSPATH'))exit;
define('AGROCOL_VERSION','8.0.0');
define('AGROCOL_OPT_SOURCES','agrocol_sources');
define('AGROCOL_OPT_LISTS','agrocol_lists');

// 1. ADMIN MENU
add_action('admin_menu',function(){
  add_menu_page('AgroEpecas Collector','Collector','manage_options','agroepecas-collector','agrocol_admin_page','dashicons-search',25);
});

// 2. AJAX salvar fontes/listas
add_action('wp_ajax_agrocol_save','agrocol_ajax_save');
function agrocol_ajax_save(){
  check_ajax_referer('agrocol_nonce','nonce');
  if(!current_user_can('read'))wp_send_json_error('Permissao negada.',403);
  $type=sanitize_text_field($_POST['dataType']??'');
  $data=json_decode(wp_unslash($_POST['payload']??''),true);
  if(json_last_error()!==JSON_ERROR_NONE)wp_send_json_error('JSON invalido.');
  if($type==='sources')update_option(AGROCOL_OPT_SOURCES,$data);
  elseif($type==='lists')update_option(AGROCOL_OPT_LISTS,$data);
  else wp_send_json_error('Tipo desconhecido.');
  wp_send_json_success();
}

// 3. AJAX busca proxy - sites cadastrados
add_action('wp_ajax_agrocol_search','agrocol_ajax_search');
add_action('wp_ajax_nopriv_agrocol_search','agrocol_ajax_search');
function agrocol_ajax_search(){
  check_ajax_referer('agrocol_nonce','nonce');
  $url=esc_url_raw(wp_unslash($_POST['url']??''));
  if(!$url)wp_send_json_error('URL vazia.');
  $response=wp_remote_get($url,[
    'timeout'=>25,
    'user-agent'=>'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
    'headers'=>['Accept-Language'=>'pt-BR,pt;q=0.9'],
  ]);
  if(is_wp_error($response))wp_send_json_error($response->get_error_message());
  $code=wp_remote_retrieve_response_code($response);
  $body=wp_remote_retrieve_body($response);
  $host=parse_url($url,PHP_URL_HOST);
  $products=agrocol_parse_products($body,$url);
  wp_send_json_success(['products'=>$products,'source'=>$host,'count'=>count($products),'status'=>$code]);
}

// 4. AJAX busca web fallback (DuckDuckGo)
add_action('wp_ajax_agrocol_websearch','agrocol_ajax_websearch');
add_action('wp_ajax_nopriv_agrocol_websearch','agrocol_ajax_websearch');
function agrocol_ajax_websearch(){
  check_ajax_referer('agrocol_nonce','nonce');
  $query=sanitize_text_field(wp_unslash($_POST['query']??''));
  if(!$query)wp_send_json_error('Query vazia.');
  $engines=[
    'https://html.duckduckgo.com/html/?q='.urlencode($query),
    'https://www.bing.com/search?q='.urlencode($query).'&setlang=pt-BR',
  ];
  $links=[];
  foreach($engines as $eng){
    $r=wp_remote_get($eng,['timeout'=>20,'user-agent'=>'Mozilla/5.0','headers'=>['Accept-Language'=>'pt-BR,pt;q=0.9']]);
    if(is_wp_error($r))continue;
    $body=wp_remote_retrieve_body($r);
    $links=agrocol_extract_search_links($body,$eng);
    if(count($links)>=3)break;
  }
  wp_send_json_success(['links'=>array_slice($links,0,8)]);
}

function agrocol_extract_search_links($html,$engine_url){
  $links=[];
  $dom=new DOMDocument('1.0','UTF-8');
  libxml_use_internal_errors(true);
  $dom->loadHTML(mb_convert_encoding($html,'HTML-ENTITIES','UTF-8'));
  libxml_clear_errors();
  $xpath=new DOMXPath($dom);
  $nodes=$xpath->query('//a[@class="result__a"] | //h2/a | //h3/a | //li[@class="b_algo"]//h2/a');
  foreach($nodes as $node){
    $href=$node->getAttribute('href');
    $title=trim($node->textContent);
    if(!$href||!$title)continue;
    if(strpos($href,'uddg=')!==false){
      parse_str(parse_url($href,PHP_URL_QUERY),$qs);
      $href=urldecode($qs['uddg']??$href);
    }
    if(strpos($href,'http')!==0)continue;
    $skip=['duckduckgo.com','bing.com','google.com','youtube.com'];
    $host=parse_url($href,PHP_URL_HOST);
    $blocked=false;
    foreach($skip as $s){if(str_contains($host??'',$s)){$blocked=true;break;}}
    if($blocked)continue;
    $links[]=['url'=>$href,'title'=>$title,'source'=>$host];
    if(count($links)>=8)break;
  }
  return $links;
}

// 5. PARSER - extrai produto do HTML
function agrocol_parse_products($html,$search_url){
  $products=[];
  $host=parse_url($search_url,PHP_URL_HOST);

  // Estrategia 1: JSON-LD Schema.org
  if(preg_match_all('/<script[^>]+type=["\']application\/ld\+json["\'][^>]*>(.*?)<\/script>/si',$html,$m)){
    foreach($m[1] as $jstr){
      $data=json_decode($jstr,true);
      if(!$data)continue;
      $items=isset($data['@graph'])?$data['@graph']:[$data];
      foreach($items as $item){
        $type=$item['@type']??'';
        if($type==='Product'){
          $offer=is_array($item['offers']??null)?($item['offers'][0]??$item['offers']??null):($item['offers']??null);
          $products[]=agrocol_build_product([
            'title'=>$item['name']??'',
            'sku'=>$item['sku']??$item['mpn']??'',
            'description'=>$item['description']??'',
            'price'=>$offer['price']??'',
            'url'=>$item['url']??$search_url,
            'brand'=>is_array($item['brand']??null)?($item['brand']['name']??''):($item['brand']??''),
          ],$search_url,$host,$html);
        }
      }
    }
  }
  if(!empty($products))return array_slice($products,0,15);

  // Estrategia 2: Open Graph
  if(preg_match('/<meta[^>]+property=["\']og:title["\'][^>]+content=["\']([^"\']+)/i',$html,$t)&&
     preg_match('/<meta[^>]+property=["\']og:url["\'][^>]+content=["\']([^"\']+)/i',$html,$u)){
    preg_match('/<meta[^>]+property=["\']og:image["\'][^>]+content=["\']([^"\']+)/i',$html,$img);
    preg_match('/<meta[^>]+property=["\']product:price:amount["\'][^>]+content=["\']([^"\']+)/i',$html,$pr);
    $products[]=agrocol_build_product(['title'=>html_entity_decode($t[1],ENT_QUOTES),'url'=>$u[1]??$search_url,'image'=>$img[1]??'','price'=>$pr[1]??''],$search_url,$host,$html);
    return $products;
  }

  // Estrategia 3: DOM scraping
  $dom=new DOMDocument('1.0','UTF-8');
  libxml_use_internal_errors(true);
  $dom->loadHTML(mb_convert_encoding($html,'HTML-ENTITIES','UTF-8'));
  libxml_clear_errors();
  $xpath=new DOMXPath($dom);
  $tqs=['//*[contains(@class,"woocommerce-loop-product__title")]','//*[contains(@class,"product-title")]','//*[contains(@class,"product_title")]','//*[contains(@class,"product-name")][self::h2 or self::h3]','//h2[contains(@class,"entry-title")]','//h3[contains(@class,"entry-title")]','//*[contains(@class,"nome-produto")]','//*[contains(@class,"titulo-produto")]'];
  $found=null;
  foreach($tqs as $q){$nodes=$xpath->query($q);if($nodes&&$nodes->length>0){$found=$nodes;break;}}
  if($found){
    foreach($found as $node){
      $title=trim($node->textContent);
      if(!$title)continue;
      $ctx=$node->parentNode;$d=0;
      while($ctx&&$d<6){$cls=$ctx->getAttribute('class')??'';if(preg_match('/product|item|card|resultado/i',$cls))break;$ctx=$ctx->parentNode;$d++;}
      $ctx=$ctx??$node->parentNode;
      $pn=$xpath->query('.//*[contains(@class,"price")]|.//*[contains(@class,"preco")]',$ctx);
      $price=$pn&&$pn->length>0?trim(preg_replace('/[^\d,.]/','',$pn->item(0)->textContent)):'';
      $in=$xpath->query('.//img',$ctx);
      $image='';
      if($in&&$in->length>0){$img=$in->item(0);$image=$img->getAttribute('data-src')?:$img->getAttribute('src');}
      $image=agrocol_abs_url($image,$search_url);
      $produrl=$search_url;
      $ln=$xpath->query('.//a[contains(@href,"http") or starts-with(@href,"/")]',$ctx);
      if($ln&&$ln->length>0)$produrl=agrocol_abs_url($ln->item(0)->getAttribute('href'),$search_url);
      $sn=$xpath->query('.//*[contains(@class,"sku")]',$ctx);
      $sku=$sn&&$sn->length>0?trim($sn->item(0)->textContent):'';
      $products[]=agrocol_build_product(['title'=>$title,'sku'=>$sku,'price'=>$price,'image'=>$image,'url'=>$produrl],$search_url,$host,$html);
      if(count($products)>=15)break;
    }
  }
  return $products;
}

// 6. BUILD PRODUCT - extrai campos prioritarios do HTML
function agrocol_build_product($base,$search_url,$host,$full_html=''){
  $title=trim($base['title']??'');
  if(!$title)return null;
  $sku=trim($base['sku']??'');
  $price=trim($base['price']??'');
  $url=$base['url']??$search_url;
  $brand=$base['brand']??'';
  $description=trim(wp_strip_all_tags($base['description']??''));

  // Tenta extrair cross-references (outros codigos OEM) do HTML
  $cross_refs=[];
  if($full_html){
    // Busca padroes comuns de tabelas de referencias cruzadas
    if(preg_match_all('/(?:ref(?:erencia)?[^<]*cross[^<]*|codigo[s]?\s+equiv[^<]*|substitui[^<]*|compativel[^<]*)([A-Z0-9\-\.]{6,20})/i',$full_html,$cm)){
      foreach(array_unique($cm[1]) as $cr){
        $cr=trim($cr);
        if($cr&&strtolower($cr)!==strtolower($sku))$cross_refs[]=$cr;
      }
    }
    // Tabelas de equivalencia
    if(preg_match('/<(?:table|div)[^>]*(?:equivalen|cross|referenc|compatibi)[^>]*>.*?<\/(?:table|div)>/si',$full_html,$tm)){
      preg_match_all('/([A-Z0-9]{2,4}[-\/]?[A-Z0-9]{4,15})/i',$tm[0],$codes);
      foreach(array_unique($codes[1]) as $c){
        $c=trim($c);
        if($c&&strlen($c)>=5&&!in_array($c,$cross_refs))$cross_refs[]=$c;
      }
    }
  }

  // Extrai medidas do titulo ou descricao
  $medidas='';
  $txt=$title.' '.$description;
  if(preg_match('/(?:dentes[^\d]*(\d+)|[\d]+\s*[xX]\s*[\d]+|[\d]+\s*mm|\d+\/\d+\"?|passo\s*[\d]+)/i',$txt,$med)){
    $medidas=trim($med[0]);
  }

  // Maquina e modelo do titulo/descricao
  $machine='';
  $model='';
  $known_brands=['Massey Ferguson','Valtra','John Deere','New Holland','Case','Agrale','Fendt','Deutz','Yanmar','Landini'];
  foreach($known_brands as $b){
    if(stripos($txt,$b)!==false){$machine=$b;break;}
  }
  if(preg_match('/(?:MF|MWM|NH|JD)?\s*\d{3,4}[a-zA-Z]?(?:\s*(?:a|ao?|\-|e)\s*\d{3,4}[a-zA-Z]?)?/i',$txt,$modm)){
    $model=trim($modm[0]);
  }

  return [
    'title'=>$title,
    'oem_code'=>$sku,
    'description'=>$description?:$title,
    'cross_refs'=>array_slice(array_unique($cross_refs),0,10),
    'medidas'=>$medidas,
    'machine'=>$machine?:$brand,
    'model'=>$model,
    'price'=>$price,
    'url'=>$url,
    'source'=>$host,
  ];
}

function agrocol_abs_url($url,$base){
  if(!$url)return '';
  if(strpos($url,'http')===0)return $url;
  $parts=parse_url($base);
  $root=($parts['scheme']??'https').'://'.($parts['host']??'');
  return strpos($url,'/')===0?$root.$url:$root.'/'.$url;
}

// 7. DEFAULTS
function agrocol_default_lists(){
  return [
    'oems'=>['John Deere','Massey Ferguson','Valtra','Fendt','New Holland','Case','LS Tractor','Agrale','Landini','Mahindra','Claas','Deutz','YTO','Yanmar','Agritech','Lovol'],
    'machineTypes'=>['Trator','Colheitadeira','Plataforma','Colhedora de Cana','Colhedora de Cafe','Colhedora de Algodao','Plantadeira','Semeadora','Pulverizador','Implementos Traseiros','Implementos Dianteiros','Distribuidor de Solidos'],
    'grupos'=>['Motor','Transmissao','Tracao','Lataria','Ar Condicionado','Sistema Hidraulico','Sistema Eletrico','Sistema Injecao Diesel','Sistema Pneumatico','Filtros'],
    'tipos'=>['Filtro de Oleo','Filtro de Ar','Filtro de Combustivel','Filtro Hidraulico','Correia','Rolamento','Retentor','Junta','Parafuso','Pino','Bucha','Cubo','Disco de Freio','Pastilha','Bomba de Agua','Bomba Hidraulica'],
  ];
}
function agrocol_default_sources(){
  return [['id'=>'1','url'=>'https://loja.agroepecas.com.br','urlPattern'=>'?s=codigo','oems'=>['Todos'],'machineTypes'=>['Diversos'],'grupos'=>['Todos'],'tipos'=>['Todos']]];
}

// 8. PAGES
function agrocol_admin_page(){
  echo '<style>.wp-admin #wpcontent,.wp-admin #wpbody-content{padding:0!important}</style>';
  echo agrocol_render_app('full');
}
add_shortcode('agroepecas_collector','agrocol_shortcode');
function agrocol_shortcode($atts){
  return agrocol_render_app('panel');
}
add_action('wp_enqueue_scripts',function(){
  global $post;
  if(is_a($post,'WP_Post')&&has_shortcode($post->post_content,'agroepecas_collector')){
    wp_enqueue_style('agro-col-fonts','https://fonts.googleapis.com/css2?family=Montserrat:wght@300;400;500;600;700&display=swap',[],null);
    wp_enqueue_script('agro-col-tailwind','https://cdn.tailwindcss.com',[],null,false);
  }
});

// 9. RENDER
function agrocol_render_app($mode='panel'){
  static $import_map_done=false;
  $sources=get_option(AGROCOL_OPT_SOURCES,null)??agrocol_default_sources();
  $lists=get_option(AGROCOL_OPT_LISTS,null)??agrocol_default_lists();
  $instance_id='agro-col-'.wp_unique_id();
  $ajax_url=admin_url('admin-ajax.php');
  $nonce=wp_create_nonce('agrocol_nonce');
  ob_start();
?>
<link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@300;400;500;600;700&display=swap" rel="stylesheet">
<script src="https://cdn.tailwindcss.com"></script>
<?php if(!$import_map_done){$import_map_done=true;?>
<script type="importmap">{"imports":{"react":"https://esm.sh/react@19.2.3","react/":"https://esm.sh/react@19.2.3/","react-dom":"https://esm.sh/react-dom@19.2.3","heroicons/react":"https://esm.sh/heroicons/react@2.2.0"}}</script>
<?php }?>
<div id="<?php echo esc_attr($instance_id);?>" style="font-family:Montserrat,sans-serif;background:#171616;color:#fff;<?php echo $mode==='full'?'min-height:100vh':'';?>"></div>
<script type="module">
// CONFIG
const ROOT_ID=<?php echo json_encode($instance_id);?>;
const APP_MODE=<?php echo json_encode($mode);?>;
const AJAX_URL=<?php echo json_encode($ajax_url);?>;
const NONCE=<?php echo json_encode($nonce);?>;
const INIT_SOURCES=<?php echo json_encode(array_values($sources));?>;
const INIT_LISTS=<?php echo json_encode($lists);?>;
// IMPORTS
import React,{useState,useRef,useEffect,useCallback} from 'react';
import {createRoot} from 'react-dom/client';
import {CloudArrowUpIcon,ArrowPathIcon,CheckCircleIcon,GlobeAltIcon,TrashIcon,PlusIcon,DocumentArrowDownIcon,MagnifyingGlassIcon,TableCellsIcon,LinkIcon,PencilSquareIcon,XMarkIcon,Cog6ToothIcon,ChevronDownIcon,TagIcon,CheckIcon,StopIcon,ExclamationTriangleIcon,PhotoIcon,ChevronRightIcon,ArrowTopRightOnSquareIcon} from 'heroicons/react/24/outline';

// UTILS
const lsGet=(k,d)=>{try{return JSON.parse(localStorage.getItem(k))??d}catch{return d}};
const lsSet=(k,v)=>{try{localStorage.setItem(k,JSON.stringify(v))}catch{}};
async function wpSave(type,data){const b=new FormData();b.append('action','agrocol_save');b.append('nonce',NONCE);b.append('dataType',type);b.append('payload',JSON.stringify(data));return (await fetch(AJAX_URL,{method:'POST',body:b})).ok;}
async function wpSearch(url){const b=new FormData();b.append('action','agrocol_search');b.append('nonce',NONCE);b.append('url',url);const r=await fetch(AJAX_URL,{method:'POST',body:b});const j=await r.json();if(!j.success)throw new Error(j.data||'Erro na busca');return j.data;}
async function wpWebSearch(query){const b=new FormData();b.append('action','agrocol_websearch');b.append('nonce',NONCE);b.append('query',query);const r=await fetch(AJAX_URL,{method:'POST',body:b});const j=await r.json();if(!j.success)throw new Error(j.data||'Erro');return j.data;}
function buildUrl(source,codigo,oem){const pat=source.urlPattern||'?s=codigo';const base=source.url.replace(/\/$/,'');const path=pat.replace(/codigo/g,encodeURIComponent(codigo)).replace(/oem/g,encodeURIComponent(oem));return base+(pat.startsWith('?')?'':'')+path;}

// MULTISELECT
function MultiSelect({label,options,selected,onChange,placeholder}){const[open,setOpen]=useState(false);const ref=useRef(null);useEffect(()=>{const h=e=>{if(ref.current&&!ref.current.contains(e.target))setOpen(false)};document.addEventListener('mousedown',h);return()=>document.removeEventListener('mousedown',h)},[]);const E=React.createElement;return E('div',{className:'space-y-1.5 relative',ref},E('label',{className:'text-[10px] font-bold text-slate-500 uppercase tracking-widest ml-1'},label),E('div',{onClick:()=>setOpen(!open),className:'w-full bg-black/40 border border-white/10 rounded-xl px-4 py-3 text-sm flex flex-wrap gap-1.5 cursor-pointer min-h-[46px] hover:border-[#EE8800]/50 transition relative'},selected.length===0?E('span',{className:'text-slate-600'},placeholder):selected.map(s=>E('span',{key:s,className:'bg-[#EE8800]/20 text-[#EE8800] text-[10px] font-bold px-2 py-0.5 rounded flex items-center gap-1 border border-[#EE8800]/30'},s,E(XMarkIcon,{className:'w-3 h-3 cursor-pointer',onClick:ev=>{ev.stopPropagation();onChange(selected.filter(i=>i!==s))}})))  ,E(ChevronDownIcon,{className:`w-4 h-4 text-slate-600 absolute right-3 top-1/2 -translate-y-1/2 transition-transform ${open?'rotate-180':''}`})),open&&E('div',{className:'absolute z-50 w-full mt-1 bg-[#252525] border border-white/10 rounded-xl shadow-2xl max-h-52 overflow-y-auto p-2 grid grid-cols-2 gap-1'},E('div',{onClick:()=>{onChange(['Todos']);setOpen(false)},className:`col-span-2 px-3 py-2 rounded-lg text-xs cursor-pointer font-bold ${selected.includes('Todos')?'bg-[#EE8800] text-black':'text-slate-400 hover:bg-white/5'}`},'TODOS'),...selected.includes('Todos')?[]:options.map(opt=>E('div',{key:opt,onClick:()=>{const ns=selected.includes(opt)?selected.filter(i=>i!==opt):[...selected.filter(i=>i!=='Todos'),opt];onChange(ns)},className:`px-3 py-2 rounded-lg text-xs cursor-pointer hover:bg-white/5 ${selected.includes(opt)?'bg-[#EE8800]/20 text-[#EE8800] border border-[#EE8800]/30':'text-slate-400'}`},opt))))}

// LISTAS MESTRAS
function ListasMestras({lists,onSave}){const[local,setLocal]=useState(JSON.parse(JSON.stringify(lists)));const[editKey,setEditKey]=useState(null);const[editVal,setEditVal]=useState('');const[saving,setSaving]=useState(false);const[saved,setSaved]=useState(false);const SECS=[{key:'oems',label:'MARCAS OEM'},{key:'machineTypes',label:'TIPOS DE MAQUINA'},{key:'grupos',label:'GRUPOS DE PECAS'},{key:'tipos',label:'TIPO DE PECAS'}];const addItem=(key,val)=>{if(!val.trim()||local[key].includes(val.trim()))return;setLocal({...local,[key]:[...local[key],val.trim()]})};const delItem=(key,item)=>setLocal({...local,[key]:local[key].filter(x=>x!==item)});const saveEdit=(key,old)=>{const nv=editVal.trim();if(nv&&nv!==old)setLocal({...local,[key]:local[key].map(x=>x===old?nv:x)});setEditKey(null)};const handleSave=async()=>{setSaving(true);await wpSave('lists',local);onSave(local);setSaving(false);setSaved(true);setTimeout(()=>setSaved(false),2000)};const E=React.createElement;return E('div',{className:'space-y-6'},E('div',{className:'grid grid-cols-1 md:grid-cols-2 xl:grid-cols-4 gap-6'},...SECS.map(({key,label})=>E('div',{key,className:'bg-[#1e1e1e] p-6 rounded-2xl border border-white/5 shadow-xl space-y-4'},E('h3',{className:'text-xs font-bold text-[#EE8800] uppercase tracking-[0.2em]'},label),E('div',{className:'flex gap-2'},E('input',{id:`add-${key}`,placeholder:'Adicionar novo...',className:'flex-1 bg-black/40 border border-white/10 rounded-xl px-4 py-3 text-sm outline-none focus:border-[#EE8800] text-white',onKeyDown:ev=>{if(ev.key==='Enter'){addItem(key,ev.target.value);ev.target.value=''}}}),E('button',{onClick:()=>{const i=document.getElementById(`add-${key}`);addItem(key,i.value);i.value=''},className:'p-3 bg-[#EE8800] text-[#171616] rounded-xl hover:scale-105 transition'},E(PlusIcon,{className:'w-5 h-5'}))),E('div',{className:'space-y-1.5 max-h-[320px] overflow-y-auto pr-1'},...local[key].map(item=>{const ek=`${key}${item}`;const isEd=editKey===ek;return E('div',{key:item,className:'flex items-center gap-2 bg-white/5 px-3 py-2 rounded-xl border border-white/5 hover:bg-white/8 group'},isEd?E('input',{autoFocus:true,value:editVal,onChange:ev=>setEditVal(ev.target.value),onKeyDown:ev=>{if(ev.key==='Enter')saveEdit(key,item);if(ev.key==='Escape')setEditKey(null)},className:'flex-1 bg-transparent border-b border-[#EE8800] outline-none text-xs text-white py-0.5'}):E('span',{className:'flex-1 text-xs text-slate-300 font-medium'},item),isEd?E('button',{onClick:()=>saveEdit(key,item),className:'text-[#EE8800] hover:text-white transition'},E(CheckIcon,{className:'w-4 h-4'})):E('button',{onClick:()=>{setEditKey(ek);setEditVal(item)},className:'text-slate-600 hover:text-[#EE8800] opacity-0 group-hover:opacity-100 transition'},E(PencilSquareIcon,{className:'w-4 h-4'})),!isEd&&E('button',{onClick:()=>delItem(key,item),className:'text-slate-600 hover:text-red-500 opacity-0 group-hover:opacity-100 transition'},E(TrashIcon,{className:'w-4 h-4'})))})))),E('div',{className:'flex justify-end'},E('button',{onClick:handleSave,disabled:saving,className:'flex items-center gap-2 bg-[#EE8800] text-[#171616] font-bold px-8 py-3 rounded-xl hover:bg-[#ff9500] transition active:scale-95 disabled:opacity-60'},saved?E(CheckCircleIcon,{className:'w-5 h-5'}):E(CloudArrowUpIcon,{className:'w-5 h-5'}),saving?'SALVANDO...':saved?'SALVO!':'SALVAR LISTAS')));}

// FONTES (igual v7 porem mantendo estrutura)
function Fontes({sources,lists,onSave}){const empty={url:'',urlPattern:'?s=codigo',oems:[],machineTypes:[],grupos:[],tipos:[]};const[items,setItems]=useState(sources);const[form,setForm]=useState(empty);const[editId,setEditId]=useState(null);const[saving,setSaving]=useState(false);const[saved,setSaved]=useState(false);const handleAdd=()=>{if(!form.url)return;const upd=editId?items.map(s=>s.id===editId?{...s,...form}:s):[...items,{...form,id:Date.now().toString(),oems:form.oems.length?form.oems:['Todos'],machineTypes:form.machineTypes.length?form.machineTypes:['Diversos'],grupos:form.grupos.length?form.grupos:['Todos'],tipos:form.tipos.length?form.tipos:['Todos']}];setItems(upd);setEditId(null);setForm(empty)};const handleSave=async()=>{setSaving(true);await wpSave('sources',items);onSave(items);setSaving(false);setSaved(true);setTimeout(()=>setSaved(false),2000)};const inp='w-full bg-black/40 border border-white/10 rounded-xl px-4 py-3 text-sm outline-none focus:border-[#EE8800] text-white placeholder-slate-600';const E=React.createElement;return E('div',{className:'grid grid-cols-1 lg:grid-cols-3 gap-8'},E('div',{className:'lg:col-span-1'},E('div',{className:'bg-[#1e1e1e] p-6 rounded-2xl border border-white/5 shadow-xl sticky top-8 space-y-4'},E('h3',{className:'text-sm font-bold flex items-center justify-between mb-2'},E('div',{className:'flex items-center gap-2'},E(editId?PencilSquareIcon:PlusIcon,{className:'w-5 h-5 text-[#EE8800]'}),editId?'EDITAR FONTE':'CADASTRAR FONTE'),editId&&E('button',{onClick:()=>{setEditId(null);setForm(empty)},className:'text-[10px] text-slate-500 hover:text-white'},'CANCELAR')),E('input',{placeholder:'https://exemplo.com.br',value:form.url,onChange:ev=>setForm({...form,url:ev.target.value}),className:inp}),E('input',{placeholder:'?s=codigo',value:form.urlPattern,onChange:ev=>setForm({...form,urlPattern:ev.target.value}),className:inp}),E(MultiSelect,{label:'OEMs',options:lists.oems,selected:form.oems,onChange:v=>setForm({...form,oems:v}),placeholder:'Selecione as Marcas...'}),E(MultiSelect,{label:'Tipos de Maquina',options:lists.machineTypes,selected:form.machineTypes,onChange:v=>setForm({...form,machineTypes:v}),placeholder:'Selecione os Tipos...'}),E(MultiSelect,{label:'Grupos de Pecas',options:lists.grupos,selected:form.grupos,onChange:v=>setForm({...form,grupos:v}),placeholder:'Selecione os Grupos...'}),E(MultiSelect,{label:'Tipo de Pecas',options:lists.tipos,selected:form.tipos,onChange:v=>setForm({...form,tipos:v}),placeholder:'Selecione os Tipos...'}),E('button',{onClick:handleAdd,disabled:!form.url,className:'w-full bg-[#EE8800] text-[#171616] font-bold py-4 rounded-xl hover:bg-[#ff9500] transition active:scale-95 disabled:opacity-20 shadow-lg mt-2'},editId?'SALVAR ALTERACOES':'ADICIONAR FONTE'))),E('div',{className:'lg:col-span-2 space-y-4'},E('div',{className:'flex justify-between items-center ml-1 mb-2'},E('h3',{className:'text-xs font-bold text-slate-600 uppercase tracking-widest'},`Fontes Cadastradas (${items.length})`),E('button',{onClick:handleSave,disabled:saving,className:'flex items-center gap-2 text-[10px] font-bold bg-[#EE8800] text-[#171616] px-4 py-2 rounded-xl hover:bg-[#ff9500] transition disabled:opacity-60'},saving?'SALVANDO...':saved?'SALVO!':'SALVAR NO SERVIDOR')),items.length===0&&E('div',{className:'bg-[#1e1e1e] rounded-2xl border border-white/5 p-12 text-center text-slate-700 font-bold tracking-widest text-xs'},'NENHUMA FONTE'),...items.map(s=>E('div',{key:s.id,className:'bg-[#1e1e1e] p-5 rounded-2xl border border-white/5 hover:border-[#EE8800]/30 transition-all shadow-xl group'},E('div',{className:'flex justify-between items-start gap-4'},E('div',{className:'flex-1 space-y-2 min-w-0'},E('div',{className:'flex flex-wrap items-center gap-2'},E('span',{className:'text-[#EE8800] font-bold text-sm truncate max-w-[260px]'},s.url),E('code',{className:'text-[10px] bg-black/40 border border-white/10 px-2 py-0.5 rounded-lg text-slate-400 font-mono'},s.urlPattern||'?s=codigo')),E('div',{className:'flex flex-wrap gap-3 text-[10px] text-slate-500 mt-1'},E('span',null,E('b',{className:'text-slate-600'},'Marcas: '),s.oems.join(', ')),E('span',null,E('b',{className:'text-slate-600'},'Grupos: '),s.grupos.join(', ')))),E('div',{className:'flex gap-2 opacity-0 group-hover:opacity-100 transition-opacity'},E('button',{onClick:()=>{setEditId(s.id);setForm({...s});window.scrollTo(0,0)},className:'p-2.5 bg-white/5 rounded-xl hover:text-[#EE8800] transition'},E(PencilSquareIcon,{className:'w-5 h-5'})),E('button',{onClick:()=>setItems(items.filter(x=>x.id!==s.id)),className:'p-2.5 bg-white/5 rounded-xl hover:text-red-500 transition'},E(TrashIcon,{className:'w-5 h-5'})))))))}

// RESULT CARD - card expansivel com campos prioritarios
function ResultCard({row,status,products,webLinks,error}){const[expanded,setExpanded]=useState(false);const E=React.createElement;
const hasData=status==='found'&&products&&products.length>0;
const hasWebLinks=status==='web-found'&&webLinks&&webLinks.length>0;
const best=hasData?products[0]:null;
return E('div',{className:`rounded-2xl border overflow-hidden shadow-xl transition-all ${status==='found'?'bg-[#1e1e1e] border-white/5':status==='searching'||status==='web-searching'?'bg-[#1e1e1e] border-white/5 animate-pulse':'bg-[#1a1a1a] border-white/5'}`},
// HEADER - clicavel para expandir
E('div',{onClick:()=>(hasData||hasWebLinks)&&setExpanded(!expanded),className:`flex items-center gap-3 px-5 py-4 ${hasData||hasWebLinks?'cursor-pointer hover:bg-white/[0.02]':''} transition-colors`},
E('div',{className:'flex items-center gap-2 flex-1 min-w-0'},
row.oem&&E('span',{className:'font-bold text-[#EE8800] text-xs uppercase tracking-tight shrink-0'},row.oem),
row.oemCode&&E('code',{className:'text-xs bg-black/40 border border-white/10 px-2.5 py-1 rounded-lg font-mono text-white shrink-0'},row.oemCode),
row.description&&E('span',{className:'text-xs text-slate-400 truncate'},row.description)),
// STATUS BADGE
E('div',{className:'flex items-center gap-2 shrink-0'},
status==='found'&&E('span',{className:'text-[9px] font-bold px-2.5 py-1 rounded-full border bg-green-900/30 border-green-700/40 text-green-400'},`${products.length} resultado${products.length>1?'s':''}`),
status==='web-found'&&E('span',{className:'text-[9px] font-bold px-2.5 py-1 rounded-full border bg-blue-900/30 border-blue-700/40 text-blue-400'},`${webLinks.length} links web`),
(status==='searching'||status==='web-searching')&&E('span',{className:'text-[9px] font-bold px-2.5 py-1 rounded-full border bg-[#EE8800]/10 border-[#EE8800]/20 text-[#EE8800]'},status==='web-searching'?'buscando web...':'buscando...'),
status==='not-found'&&E('span',{className:'text-[9px] font-bold px-2.5 py-1 rounded-full border bg-white/5 border-white/10 text-slate-600'},'nao encontrado'),
status==='no-source'&&E('span',{className:'text-[9px] font-bold px-2.5 py-1 rounded-full border bg-red-900/20 border-red-700/30 text-red-500'},'sem fonte'),
(hasData||hasWebLinks)&&E(ChevronRightIcon,{className:`w-4 h-4 text-slate-600 transition-transform ${expanded?'rotate-90':''}`})),
),
// PREVIEW (melhor resultado resumido - sempre visivel quando encontrado)
hasData&&!expanded&&E('div',{className:'px-5 pb-4 flex flex-wrap gap-6'},
best.description&&best.description!==best.title&&E('div',{className:'space-y-0.5'},E('span',{className:'text-[9px] font-bold text-slate-600 uppercase tracking-widest block'},'Descricao'),E('span',{className:'text-xs text-slate-300'},best.description.substring(0,80)+(best.description.length>80?'...':''))),
best.oem_code&&E('div',{className:'space-y-0.5'},E('span',{className:'text-[9px] font-bold text-slate-600 uppercase tracking-widest block'},'Codigo OEM'),E('code',{className:'text-xs font-mono text-white'},best.oem_code)),
best.source&&E('div',{className:'space-y-0.5'},E('span',{className:'text-[9px] font-bold text-slate-600 uppercase tracking-widest block'},'Fonte'),E('a',{href:best.url,target:'_blank',className:'text-xs text-[#EE8800] hover:underline flex items-center gap-1'},best.source,E(ArrowTopRightOnSquareIcon,{className:'w-3 h-3'}))),
),
// EXPANDED - detalhes completos
expanded&&hasData&&E('div',{className:'border-t border-white/5 divide-y divide-white/5'},
...products.slice(0,5).map((p,j)=>E('div',{key:j,className:'px-5 py-4 space-y-3'},
E('div',{className:'grid grid-cols-2 md:grid-cols-3 lg:grid-cols-4 gap-3'},
E('div',{className:'space-y-1'},E('span',{className:'text-[9px] font-bold text-[#EE8800] uppercase tracking-widest block'},'Codigo OEM'),E('code',{className:'text-sm font-mono font-bold text-white'},p.oem_code||'-')),
E('div',{className:'col-span-2 space-y-1'},E('span',{className:'text-[9px] font-bold text-[#EE8800] uppercase tracking-widest block'},'Descricao'),E('span',{className:'text-sm text-white'},p.description||p.title||'-')),
p.cross_refs&&p.cross_refs.length>0&&E('div',{className:'col-span-2 space-y-1'},E('span',{className:'text-[9px] font-bold text-slate-500 uppercase tracking-widest block'},'Outros Codigos OEM'),E('div',{className:'flex flex-wrap gap-1.5'},...p.cross_refs.map(c=>E('code',{key:c,className:'text-[10px] bg-white/5 border border-white/10 px-2 py-0.5 rounded text-slate-300'},c)))),
p.medidas&&E('div',{className:'space-y-1'},E('span',{className:'text-[9px] font-bold text-slate-500 uppercase tracking-widest block'},'Medidas'),E('span',{className:'text-xs text-slate-300'},p.medidas)),
p.machine&&E('div',{className:'space-y-1'},E('span',{className:'text-[9px] font-bold text-slate-500 uppercase tracking-widest block'},'Maquina'),E('span',{className:'text-xs text-slate-300'},p.machine)),
p.model&&E('div',{className:'space-y-1'},E('span',{className:'text-[9px] font-bold text-slate-500 uppercase tracking-widest block'},'Modelo'),E('span',{className:'text-xs text-slate-300'},p.model)),
E('div',{className:'space-y-1'},E('span',{className:'text-[9px] font-bold text-slate-500 uppercase tracking-widest block'},'Fonte'),E('a',{href:p.url,target:'_blank',className:'text-xs text-[#EE8800] hover:underline flex items-center gap-1'},p.source,E(ArrowTopRightOnSquareIcon,{className:'w-3 h-3'})))),
)),
),
// WEB LINKS
expanded&&hasWebLinks&&E('div',{className:'border-t border-white/5 p-4 space-y-2'},
E('p',{className:'text-[9px] font-bold text-blue-400 uppercase tracking-widest mb-3'},'Resultados da busca web - clique para acessar'),
...webLinks.map((l,j)=>E('a',{key:j,href:l.url,target:'_blank',className:'flex items-start gap-3 p-3 rounded-xl bg-white/3 hover:bg-white/8 border border-white/5 transition-colors group'},E(GlobeAltIcon,{className:'w-4 h-4 text-blue-400 mt-0.5 shrink-0'}),E('div',{className:'flex-1 min-w-0'},E('p',{className:'text-xs font-medium text-white truncate group-hover:text-blue-300'},l.title),E('p',{className:'text-[10px] text-slate-600 truncate'},l.source)),E(ArrowTopRightOnSquareIcon,{className:'w-3.5 h-3.5 text-slate-600 group-hover:text-blue-400 shrink-0 mt-0.5'}))),
),
// NOT FOUND
status==='not-found'&&E('div',{className:'px-5 pb-4 text-xs text-slate-600 italic'},'Nenhum resultado encontrado nas fontes cadastradas.'),
);}

// PAINEL BUSCA
function PainelBusca({lists,sources}){const[filterOem,setFilterOem]=useState('');const[filterMachine,setFilterMachine]=useState('');const[filterGrupo,setFilterGrupo]=useState('');const[filterTipo,setFilterTipo]=useState('');const[pastedText,setPastedText]=useState('');const[results,setResults]=useState([]);const[running,setRunning]=useState(false);const stopRef=useRef(false);const fileRef=useRef(null);
const getActiveSources=useCallback((oem)=>sources.filter(s=>{const mO=s.oems.includes('Todos')||!oem||s.oems.some(o=>o.toLowerCase().includes(oem.toLowerCase()));const mM=s.machineTypes.includes('Todos')||s.machineTypes.includes('Diversos')||!filterMachine||s.machineTypes.some(m=>m.toLowerCase().includes(filterMachine.toLowerCase()));const mG=s.grupos.includes('Todos')||!filterGrupo||s.grupos.some(g=>g.toLowerCase().includes(filterGrupo.toLowerCase()));const mT=s.tipos.includes('Todos')||!filterTipo||s.tipos.some(t=>t.toLowerCase().includes(filterTipo.toLowerCase()));return mO&&mM&&mG&&mT}),[sources,filterMachine,filterGrupo,filterTipo]);

const processItems=async(items)=>{stopRef.current=false;setRunning(true);const initial=items.map(row=>({row,status:'searching',products:[],webLinks:[],error:''}));setResults(initial);
for(let i=0;i<items.length;i++){if(stopRef.current)break;const row=items[i];const active=getActiveSources(row.oem||filterOem);
if(active.length===0){setResults(prev=>{const u=[...prev];u[i]={row,status:'no-source',products:[],webLinks:[],error:'Sem fonte compativel'};return u});continue;}
const allProducts=[];
for(const src of active){if(stopRef.current)break;const url=buildUrl(src,row.oemCode||row.description||'',row.oem||filterOem||'');try{const data=await wpSearch(url);if(data.products&&data.products.length>0){const filtered=data.products.filter(p=>p!==null);allProducts.push(...filtered)}}catch(e){}}
if(allProducts.length>0){setResults(prev=>{const u=[...prev];u[i]={row,status:'found',products:allProducts,webLinks:[],error:''};return u});}
else{
// Fallback: busca web
setResults(prev=>{const u=[...prev];u[i]={row,status:'web-searching',products:[],webLinks:[],error:''};return u});
const q=`${row.oem||''} ${row.oemCode||row.description||''} peca agricola`.trim();
try{const wdata=await wpWebSearch(q);const links=wdata.links||[];setResults(prev=>{const u=[...prev];u[i]={row,status:links.length>0?'web-found':'not-found',products:[],webLinks:links,error:''};return u});}catch(e){setResults(prev=>{const u=[...prev];u[i]={row,status:'not-found',products:[],webLinks:[],error:''};return u});}
}
if(i<items.length-1)await new Promise(r=>setTimeout(r,300));}
setRunning(false);};

const parseCSV=(lines)=>{const headers=lines[0].toLowerCase().split(',').map(h=>h.trim());return lines.slice(1).filter(l=>l.trim()).map(line=>{const vals=line.split(',').map(v=>v.trim().replace(/^"|"$/g,''));const row={machineType:filterMachine,grupo:filterGrupo,tipo:filterTipo};headers.forEach((h,idx)=>{if(h.includes('oem')&&(h.includes('code')||h.includes('codigo')))row.oemCode=vals[idx];else if(h==='oem'||h.includes('marca'))row.oem=vals[idx]||filterOem;else if(h.includes('description')||h.includes('descri'))row.description=vals[idx];else if(h.includes('machine')||h.includes('maquin'))row.machineType=vals[idx]||filterMachine;});return row;});};
const handleFile=ev=>{const file=ev.target.files?.[0];if(!file)return;const reader=new FileReader();reader.onload=e=>processItems(parseCSV(e.target.result.split('\n')));reader.readAsText(file);if(fileRef.current)fileRef.current.value=''};
const handlePaste=()=>{if(!pastedText.trim())return;const data=pastedText.split('\n').filter(l=>l.trim()).map(line=>{const v=line.split(',').map(x=>x.trim());return{oem:v[0]||filterOem,oemCode:v[1]||'',description:v[2]||'',machineType:v[3]||filterMachine,grupo:filterGrupo,tipo:filterTipo};});processItems(data);setPastedText('')};
const dlTemplate=()=>{const csv='Marca OEM,Codigo OEM,Descricao,Tipo de Maquina\nDeere,AL150000,Filtro de oleo,Trator\n';Object.assign(document.createElement('a'),{href:URL.createObjectURL(new Blob([csv],{type:'text/csv'})),download:'template-collector.csv'}).click()};
const total=results.length;const done=results.filter(r=>r.status!=='searching'&&r.status!=='web-searching').length;const found=results.filter(r=>r.status==='found'||r.status==='web-found').length;
const E=React.createElement;const sel='w-full bg-black/40 border border-white/10 rounded-xl px-4 py-3 text-sm focus:border-[#EE8800] outline-none transition appearance-none text-white';
return E('div',{className:'space-y-6 p-4 md:p-6'},
// FILTROS
E('div',{className:'grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 bg-[#1e1e1e] p-6 rounded-2xl border border-white/5 shadow-2xl'},
...([['Marca OEM','oems',filterOem,setFilterOem,'Todas as Marcas'],['Tipo de Maquina','machineTypes',filterMachine,setFilterMachine,'Todas as Maquinas'],['Grupo de Pecas','grupos',filterGrupo,setFilterGrupo,'Todos os Grupos'],['Tipo de Peca','tipos',filterTipo,setFilterTipo,'Todos os Tipos']]).map(([lbl,key,val,set,ph])=>E('div',{key,className:'space-y-2'},E('label',{className:'text-[10px] font-bold text-slate-500 uppercase tracking-widest ml-1'},lbl),E('div',{className:'relative'},E('select',{value:val,onChange:ev=>set(ev.target.value),className:sel},E('option',{value:''},ph),...(lists[key]||[]).map(o=>E('option',{key:o,value:o},o))),E(ChevronDownIcon,{className:'w-4 h-4 absolute right-4 top-3.5 text-slate-600 pointer-events-none'})))),
),
// ACOES
E('div',{className:'flex items-center gap-3 flex-wrap'},
E('button',{onClick:()=>fileRef.current?.click(),disabled:running,className:'flex items-center gap-2 px-5 py-3 bg-[#EE8800] text-[#171616] font-bold rounded-xl hover:bg-[#ff9500] transition active:scale-95 disabled:opacity-50'},E(CloudArrowUpIcon,{className:'w-5 h-5'}),'UPLOAD CSV'),
E('button',{onClick:dlTemplate,className:'flex items-center gap-2 px-5 py-3 bg-white/5 border border-white/10 text-white font-bold rounded-xl hover:text-[#EE8800] transition'},E(DocumentArrowDownIcon,{className:'w-5 h-5'}),'TEMPLATE'),
running&&E('button',{onClick:()=>{stopRef.current=true},className:'flex items-center gap-2 px-5 py-3 bg-red-600/20 border border-red-600/30 text-red-400 font-bold rounded-xl hover:bg-red-600/30 transition'},E(StopIcon,{className:'w-5 h-5'}),'PARAR'),
results.length>0&&!running&&E('button',{onClick:()=>setResults([]),className:'flex items-center gap-2 px-5 py-3 bg-white/5 border border-white/10 text-slate-400 font-bold rounded-xl hover:text-red-400 transition'},E(ArrowPathIcon,{className:'w-5 h-5'}),'LIMPAR'),
E('input',{type:'file',ref:fileRef,onChange:handleFile,accept:'.csv',className:'hidden'}),
),
// ENTRADA RAPIDA
E('div',{className:'bg-[#1e1e1e] p-6 rounded-2xl border border-white/5 shadow-2xl space-y-4'},
E('div',{className:'flex justify-between items-center'},
E('label',{className:'text-[10px] font-bold text-slate-500 uppercase tracking-widest'},'Entrada Rapida'),
E('span',{className:'text-[9px] text-slate-600 italic'},'Formato: Marca, Codigo OEM, Descricao, Maquina - uma por linha')),
E('textarea',{value:pastedText,onChange:ev=>setPastedText(ev.target.value),placeholder:'Ex: Deere, AL150000, Filtro de oleo, Trator\nFerguson, 3637305M1, Filtro de Ar, Trator',className:'w-full h-28 bg-black/40 border border-white/10 rounded-xl px-4 py-3 text-sm outline-none focus:border-[#EE8800] resize-none font-mono text-white'}),
E('button',{onClick:handlePaste,disabled:!pastedText.trim()||running,className:'w-full bg-white/5 border border-white/10 text-white font-bold py-3 rounded-xl hover:bg-white/10 transition disabled:opacity-20 flex items-center justify-center gap-2'},E(MagnifyingGlassIcon,{className:'w-5 h-5'}),'PESQUISAR PECAS'),
),
// PROGRESSO
running&&E('div',{className:'bg-[#1e1e1e] p-5 rounded-2xl border border-white/5 text-[#EE8800]'},
E('div',{className:'flex justify-between text-[11px] font-bold mb-2'},E('span',null,'PESQUISANDO...'),E('span',null,`${done}/${total}`)),
E('div',{className:'h-1.5 bg-black/40 rounded-full overflow-hidden'},E('div',{className:'h-full bg-[#EE8800] transition-all duration-500',style:{width:`${total?Math.round(done/total*100):0}%`}})),
),
// SUMARIO
results.length>0&&!running&&E('div',{className:'flex items-center gap-4 ml-1'},
E('span',{className:'text-xs font-bold text-slate-500 uppercase tracking-widest'},`${total} peca${total!==1?'s':''} pesquisada${total!==1?'s':''}`),
E('span',{className:'text-xs font-bold text-[#EE8800]'},`${found} com resultado`),
total-found>0&&E('span',{className:'text-xs text-slate-600'},`${total-found} sem resultado`),
),
// RESULTADOS
results.length>0&&E('div',{className:'space-y-3'},...results.map((r,i)=>E(ResultCard,{key:i,...r}))),
// VAZIO
results.length===0&&E('div',{className:'bg-[#1e1e1e] rounded-2xl border border-white/5 py-24 text-center'},E('div',{className:'flex flex-col items-center gap-3 text-slate-700'},E(MagnifyingGlassIcon,{className:'w-12 h-12 opacity-20'}),E('p',{className:'font-bold uppercase tracking-[0.3em] text-sm opacity-30'},'AGUARDANDO CODIGOS DE PECAS'))),
);}

// FULL APP (admin)
function FullApp(){const[activeTab,setActiveTab]=useState('panel');const[sources,setSources]=useState(INIT_SOURCES);const[lists,setLists]=useState(INIT_LISTS);const TABS=[{id:'panel',Icon:TableCellsIcon,label:'PAINEL'},{id:'sources',Icon:LinkIcon,label:'FONTES'},{id:'config',Icon:Cog6ToothIcon,label:'LISTAS MESTRAS'}];const E=React.createElement;return E('div',{className:'min-h-screen bg-[#171616] text-white p-4 md:p-8',style:{fontFamily:'Montserrat,sans-serif'}},E('header',{className:'max-w-7xl mx-auto flex flex-col lg:flex-row justify-between items-center mb-8 gap-6'},E('div',{className:'flex items-center gap-3'},E('img',{src:'https://i.imgur.com/xqCuadH.png',alt:'Logo',className:'h-9 w-auto'}),E('h1',{className:'text-2xl font-bold uppercase tracking-tighter'},'Agroepecas ',E('span',{className:'text-[#EE8800]'},'Collector'))),E('nav',{className:'flex bg-white/5 p-1 rounded-2xl border border-white/10 shadow-lg'},...TABS.map(t=>E('button',{key:t.id,onClick:()=>setActiveTab(t.id),className:`px-5 py-2.5 rounded-xl text-[10px] font-bold transition-all flex items-center gap-2 ${activeTab===t.id?'bg-[#EE8800] text-[#171616]':'text-slate-400 hover:text-white'}`},E(t.Icon,{className:'w-4 h-4'}),t.label)))),E('main',{className:'max-w-7xl mx-auto'},activeTab==='panel'&&E(PainelBusca,{lists,sources}),activeTab==='sources'&&E(Fontes,{sources,lists,onSave:setSources}),activeTab==='config'&&E(ListasMestras,{lists,onSave:setLists})),E('footer',{className:'max-w-7xl mx-auto mt-16 pb-10 text-center'},E('div',{className:'h-px w-16 bg-white/5 mx-auto mb-5'}),E('p',{className:'text-[9px] text-slate-700 font-bold uppercase tracking-[0.5em]'},'Agroepecas Collector v8.0 WordPress Edition')));}
// PANEL ONLY (shortcode)
function PainelOnlyApp(){return React.createElement('div',{style:{fontFamily:'Montserrat,sans-serif',background:'#171616',color:'#fff',borderRadius:'1rem',overflow:'hidden'}},React.createElement('div',{style:{display:'flex',alignItems:'center',gap:'12px',padding:'1.5rem 1.5rem 0'}},React.createElement('img',{src:'https://i.imgur.com/xqCuadH.png',alt:'AgroEpecas',style:{height:'2rem'}}),React.createElement('h2',{style:{fontSize:'1.1rem',fontWeight:700,textTransform:'uppercase',letterSpacing:'-0.04em',margin:0}},'Agroepecas ',React.createElement('span',{style:{color:'#EE8800'}},'Collector'))),React.createElement(PainelBusca,{lists:INIT_LISTS,sources:INIT_SOURCES}));}
// MOUNT
const c=document.getElementById(ROOT_ID);
if(c){const root=createRoot(c);root.render(React.createElement(APP_MODE==='full'?FullApp:PainelOnlyApp,null));}
</script>
<?php
  return ob_get_clean();
}
