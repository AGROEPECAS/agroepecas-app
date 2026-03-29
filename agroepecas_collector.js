
(function($){
'use strict';
const AP=window.Agroepeças||{};

function esc(s){return $('<div>').text(String(s||'')).html()}
function toast(msg,type='info'){
  const c=type==='error'?'#c0392b':type==='ok'?'#27ae60':'#f5a623';
  const $t=$('<div>').css({position:'fixed',bottom:'24px',right:'24px',background:c,color:'#fff',
    padding:'10px 18px',borderRadius:'8px',fontSize:'.82rem',fontWeight:'700',zIndex:99999,
    boxShadow:'0 4px 12px rgba(0,0,0,.4)'}).text(msg).appendTo('body');
  setTimeout(()=>$t.fadeOut(300,()=>$t.remove()),3000);
}
function ajax(action,data,cb){
  $.post(AP.ajax_url,Object.assign({action:'agroepecas_collector_'+action,nonce:AP.nonce},data),cb,'json')
   .fail(()=>toast('Erro de conexão','error'));
}

/* ── PAINEL ── */
function buildRow(r,saved){
  const imgCell=r.url_imagem
    ?`<img src="${esc(r.url_imagem)}" class="ap-row-img" onerror="this.style.display='none'">`
    :`<div class="ap-no-img">—</div>`;
  const method=r.metodo?`<span class="ap-badge-method">${esc(r.metodo)}</span>`:'';
  const saveBtn=saved
    ?`<button class="ap-btn-del" data-id="${esc(r.id)}">Remover</button>`
    :`<button class="ap-btn-save" data-row='${JSON.stringify(r).replace(/'/g,"\\'")}'>Salvar</button>`;
  return`<tr>
    <td>${esc(r.oem)}</td>
    <td><strong>${esc(r.codigo_oem)}</strong></td>
    <td>${esc(r.descricao)}${method}</td>
    <td>${esc(r.outros_codigos)}</td>
    <td><input class="ap-inline-edit" value="${esc(r.conversao||'')}" data-field="conversao" placeholder="—"/></td>
    <td><input class="ap-inline-edit" value="${esc(r.marca_conversao||'')}" data-field="marca_conversao" placeholder="—"/></td>
    <td>${esc(r.medidas)}</td>
    <td><select class="ap-inline-sel" data-field="maquina">${apMaquinaOptions(r.maquina)}</select></td>
    <td><input class="ap-inline-edit" value="${esc(r.modelo||'')}" data-field="modelo" placeholder="—"/></td>
    <td>${imgCell}</td>
    <td>${r.preco_venda?'R$ '+parseFloat(r.preco_venda).toFixed(2):''}</td>
    <td>${esc(r.fabricantes)}</td>
    <td>${esc(r.revendedores)}</td>
    <td><a href="${esc(r._search_url||r.fonte_url)}" target="_blank" class="ap-fonte-link">↗ abrir</a></td>
    <td>${saveBtn}</td>
  </tr>`;
}

// Populate machine type options from the page selects
function apMaquinaOptions(selected){
  let opts='<option value="">—</option>';
  $('#f-maquina option').each(function(){
    const v=$(this).val();
    if(!v)return;
    opts+=`<option${v===selected?' selected':''}>${esc(v)}</option>`;
  });
  return opts;
}

function renderResults(rows,saved){
  const $tbody=$('#results-tbody');
  if(!rows||!rows.length){
    $tbody.html('<tr class="ap-empty"><td colspan="15">Nenhum resultado encontrado.</td></tr>');
    $('#result-count').text(''); return;
  }
  $tbody.html(rows.map(r=>buildRow(r,saved)).join(''));
  $('#result-count').text(rows.length+' resultado(s)');
}

// Inline field styling
$(document).on('focus','.ap-inline-edit,.ap-inline-sel',function(){
  $(this).css({background:'#111',border:'1px solid #f5a623',borderRadius:'4px',color:'#fff',padding:'4px 6px',fontSize:'.78rem',width:'100%',boxSizing:'border-box'});
});

// Search
$('#btn-search').on('click',function(){
  const oem=$('#s-oem').val(), codigo=$('#s-codigo').val().trim();
  if(!codigo){toast('Informe o Código OEM','error');return;}
  $('#search-status').show();$('#status-msg').text('Pesquisando…');
  $(this).prop('disabled',true);
  ajax('search',{oem,codigo_oem:codigo},function(res){
    $('#search-status').hide();$('#btn-search').prop('disabled',false);
    if(res.success){renderResults(res.data.results,false);
      if(!res.data.total)toast('Nenhum resultado nas fontes','info');
      else toast(res.data.total+' resultado(s) encontrado(s)','ok');
    }else toast(res.data.message||'Erro na pesquisa','error');
  });
});
$('#s-codigo').on('keypress',function(e){if(e.which===13)$('#btn-search').click();});

// Process paste
$('#btn-process-paste').on('click',function(){
  const lines=$('#quick-entry').val().split('\n').filter(l=>l.trim());
  if(!lines.length){toast('Nada para processar','error');return;}
  const rows=lines.map(line=>{
    const p=line.split(',').map(s=>s.trim());
    return{oem:p[0]||'',codigo_oem:p[1]||'',descricao:p[2]||'',maquina:p[3]||'',
      outros_codigos:'',conversao:'',marca_conversao:'',medidas:'',modelo:'',
      url_imagem:'',preco_venda:'',fabricantes:'',revendedores:'',fonte_url:'',metodo:'manual'};
  });
  renderResults(rows,false);toast(rows.length+' linha(s) processada(s)','ok');
});

// Save
$(document).on('click','.ap-btn-save',function(){
  const $tr=$(this).closest('tr');
  // Collect inline edits before saving
  const row=JSON.parse($(this).attr('data-row').replace(/\\'/g,"'"));
  $tr.find('.ap-inline-edit').each(function(){row[$(this).data('field')]=$(this).val();});
  $tr.find('.ap-inline-sel').each(function(){row[$(this).data('field')]=$(this).val();});
  ajax('save_result',row,function(res){
    if(res.success)toast('Salvo!','ok'); else toast('Erro ao salvar','error');
  });
});

// Delete saved
$(document).on('click','.ap-btn-del',function(){
  ajax('delete_result',{id:$(this).data('id')},()=>toast('Removido','ok'));
  $(this).closest('tr').fadeOut(300,function(){$(this).remove();});
});

// Load from DB
$('#btn-load-db').on('click',function(){
  ajax('get_results',{oem:$('#f-marca').val(),maquina:$('#f-maquina').val()},function(res){
    if(res.success)renderResults(res.data.results,true);
  });
});

// Clear
$('#btn-clear').on('click',function(){
  $('#results-tbody').html('<tr class="ap-empty"><td colspan="15">Nenhum resultado. Use a pesquisa acima.</td></tr>');
  $('#result-count').text('');
});

// Export CSV
$('#btn-export-csv').on('click',function(){
  ajax('export_csv',{},function(res){
    if(!res.success){toast('Erro ao exportar','error');return;}
    const blob=new Blob([res.data.csv],{type:'text/csv;charset=utf-8;'});
    const a=document.createElement('a');
    a.href=URL.createObjectURL(blob);a.download='agroepecas_collector_export.csv';a.click();
    toast('CSV exportado!','ok');
  });
});

/* ── FONTES PAGE ── */
$('#btn-add-source').on('click',function(){
  const url=$('#f-url').val().trim();
  if(!url){toast('URL é obrigatória','error');return;}
  const marcas=$('#f-marcas').val()||['TODOS'];
  const cats=$('#f-cats').val()||['TODOS'];
  ajax('add_source',{
    nome:$('#f-nome').val()||url,url,
    search_pattern:$('#f-pattern').val()||'?s={codigo}',
    marcas:marcas.join(','),maquinas:'TODOS',
    categorias:cats.join(','),tipo:$('#f-tipo').val()
  },function(res){
    if(res.success){
      const s=res.data;
      const fullPattern=s.url.replace(/\/$/,'')+'/'+s.search_pattern.replace(/^\//,'');
      $('#sources-list').append(`
        <div class="ap-source-item" data-id="${s.id}">
          <div class="ap-source-top">
            <div class="ap-source-left">
              <span class="ap-source-nome">${esc(s.nome)}</span>
              <a href="${esc(s.url)}" target="_blank" class="ap-source-url">${esc(s.url)}</a>
            </div>
            <div class="ap-source-right">
              <span class="ap-badge">${esc(s.tipo)}</span>
              <button class="ap-toggle-source ap-on" data-id="${s.id}">ON</button>
              <button class="ap-del-source dashicons dashicons-trash" data-id="${s.id}"></button>
            </div>
          </div>
          <div class="ap-source-pattern">
            <span class="ap-label-sm">BUSCA:</span>
            <code>${esc(fullPattern)}</code>
          </div>
          <div class="ap-source-meta">
            <span><b>MARCAS:</b> ${esc(s.marcas)}</span>
            <span><b>CATS:</b> ${esc(s.categorias)}</span>
          </div>
        </div>`);
      $('#f-url,#f-nome').val('');
      toast('Fonte adicionada!','ok');
    }else toast(res.data.message||'Erro','error');
  });
});

$(document).on('click','.ap-del-source',function(){
  ajax('delete_source',{id:$(this).data('id')},()=>toast('Fonte removida','ok'));
  $(this).closest('.ap-source-item').fadeOut(300,function(){$(this).remove();});
});

$(document).on('click','.ap-toggle-source',function(){
  const $btn=$(this),$item=$btn.closest('.ap-source-item');
  ajax('toggle_source',{id:$btn.data('id')},function(res){
    if(res.success){
      const on=res.data.ativo;
      $btn.toggleClass('ap-on',!!on).toggleClass('ap-off',!on).text(on?'ON':'OFF');
      $item.toggleClass('ap-source-off',!on);
    }
  });
});

/* ── LISTAS MESTRAS PAGE ── */
$(document).on('click','.ap-lista-add-btn',function(){
  const tipo=$(this).data('tipo');
  const $inp=$(this).siblings('.ap-lista-input');
  const valor=$inp.val().trim();
  if(!valor){toast('Digite um valor','error');return;}
  ajax('add_list_item',{tipo,valor},function(res){
    if(res.success){
      $(`#lista-${tipo}`).append(`<li data-id="${res.data.id}">
        <span>${esc(res.data.valor)}</span>
        <button class="ap-lista-del dashicons dashicons-trash" data-id="${res.data.id}" data-tipo="${esc(tipo)}"></button>
      </li>`);
      $inp.val('');toast('Item adicionado!','ok');
    }else toast(res.data.message,'error');
  });
});
$(document).on('click','.ap-lista-del',function(){
  ajax('delete_list_item',{id:$(this).data('id')},()=>toast('Removido','ok'));
  $(this).closest('li').fadeOut(300,function(){$(this).remove();});
});
$(document).on('keypress','.ap-lista-input',function(e){if(e.which===13)$(this).siblings('.ap-lista-add-btn').click();});

})(jQuery);
