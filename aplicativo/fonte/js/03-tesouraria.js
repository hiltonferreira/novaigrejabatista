  const treasuryYear = () => NibDaily.dayKey(new Date()).slice(0, 4);
  const contributionTypes = ['Dízimo', 'Oferta', 'Campanha'];
  const contributionStatus = { ok: 'Confirmado', reported: 'Realizado por você', pending: 'Aguardando confirmação' };
  const treasuryStatus = { ...contributionStatus, reported: 'Em conferência', pending: 'Pix gerado' };
  const contributionPayments = items => items.filter(item => item.status === 'ok');

  function contributionParts(items) {
    return contributionTypes.map(type => `<div><dt>${escape(typeLabel(type))}</dt><dd>${money(historyTotal(items.filter(item => item.type === type)))}</dd></div>`).join('');
  }

  function treasuryContributorsPage() {
    if (!canViewTreasury()) return '';
    const t = state.treasuryContributors || {};
    const found = t.people?.map(person => `<li><button type="button" class="tes-giver${Number(person.id) === t.personId ? ' is-active' : ''}" data-treasury-person="${Number(person.id)}" aria-pressed="${Number(person.id) === t.personId}"><strong>${escape(person.nome)}</strong></button></li>`).join('');
    const search = `<section class="box dash-box"><h2>Buscar contribuinte</h2><form class="tes-search" id="treasury-contributors-search"><label for="treasury-contributor-name">Nome</label><input id="treasury-contributor-name" name="nome" type="search" value="${escape(t.name || '')}" maxlength="120" required><button type="submit" class="action">Buscar</button></form>
      ${t.people ? found ? `<ul class="tes-giver-list">${found}</ul>` : '<p>Nenhum contribuinte encontrado.</p>' : ''}
    </section>`;
    const history = t.personId ? treasuryContributorHistory(t) : '<section class="box tes-empty"><p>Selecione um contribuinte para consultar o histórico.</p></section>';
    return `<div role="status">${t.loading ? '<p>Carregando…</p>' : ''}${t.error ? `<p>${escape(t.error)}</p>` : ''}</div><div class="tes-givers-layout">${search}${history}</div>${t.declaration ? treasuryDeclaration(t.declaration) : ''}`;
  }

  function treasuryContributorHistory(t) {
    const year = t.year || treasuryYear();
    const person = t.history?.pessoa || t.people?.find(p => Number(p.id) === t.personId);
    const items = t.history?.lancamentos || [];
    const confirmed = contributionPayments(items);
    const pending = items.filter(item => item.status === 'reported');
    const rows = items.map(item => `<tr><td>${escape(shortDate(item.day))}</td><td>${escape(typeLabel(item.type))}</td><td>${escape(treasuryStatus[item.status])}</td><td class="num">${money(item.amount)}</td></tr>`).join('');
    return `<section class="box dash-box"><h2>${escape(person?.nome || 'Histórico individual')}</h2>
      <form class="tes-search" id="treasury-contributor-year"><label for="treasury-year">Ano</label><input id="treasury-year" type="number" name="ano" value="${escape(year)}" min="1000" max="${treasuryYear()}" required><button type="submit" class="action">Consultar</button></form>
      ${t.history ? `<dl class="bank-details history-parts"><div><dt>Total confirmado</dt><dd>${money(historyTotal(confirmed))}</dd></div><div><dt>Em conferência</dt><dd>${money(historyTotal(pending))}</dd></div>${contributionParts(confirmed)}</dl>
      ${rows ? `<div class="tes-table-wrap"><table class="tes-table is-compact"><thead><tr><th>Data</th><th>Categoria</th><th>Situação</th><th class="num">Valor</th></tr></thead><tbody>${rows}</tbody></table></div>` : '<p>Nenhum lançamento no ano selecionado.</p>'}
      ${confirmed.length ? '<button type="button" class="action" data-treasury-declaration>Gerar declaração anual</button>' : ''}` : ''}
    </section>`;
  }

  function treasuryDeclaration(declaration) {
    const confirmed = declaration.lancamentos;
    return `<section class="box tes-print tes-decl" aria-labelledby="treasury-declaration-title">
      <div class="tes-decl-head"><img src="assets/logo.svg" alt="" width="90" height="38"><div><strong>Nova Igreja Batista</strong><small>CNPJ 40.518.758/0001-30 · Ariquemes, RO</small></div></div>
      <h2 id="treasury-declaration-title" tabindex="-1">Declaração anual de contribuições · ${escape(declaration.ano)}</h2>
      <p>Declaramos que <strong>${escape(declaration.pessoa.nome)}</strong> tem contribuições confirmadas pela Nova Igreja Batista no ano de ${escape(declaration.ano)}, no total de <strong>${money(historyTotal(confirmed))}</strong>.</p>
      <dl class="bank-details history-parts">${contributionParts(confirmed)}</dl>
      <div class="tes-sign"><span>Tesouraria</span><span>Pastor presidente</span></div>
      <div class="tes-actions tes-noprint"><button type="button" class="action" data-print-treasury-declaration>Imprimir ou salvar em PDF</button><button type="button" class="action" data-close-treasury-declaration>Fechar declaração</button></div>
    </section>`;
  }

  async function searchTreasuryContributors(name) {
    const t = { name: name.trim(), loading: true };
    state.treasuryContributors = t;
    await runTreasuryQuery(t, async () => { t.people = (await NibConta.buscarContribuintes(t.name)).pessoas; });
  }

  async function loadTreasuryContributor(id, year = treasuryYear()) {
    const t = { ...state.treasuryContributors, personId: id, year, history: null, declaration: null, error: '', loading: true };
    state.treasuryContributors = t;
    await runTreasuryQuery(t, async () => { t.history = await NibConta.historicoContribuinte({ id, ano: year }); });
  }

  async function openTreasuryDeclaration() {
    const t = { ...state.treasuryContributors, error: '', declaration: null, loading: true };
    state.treasuryContributors = t;
    await runTreasuryQuery(t, async () => {
      t.declaration = await NibConta.declararContribuinte({ id: t.personId, ano: t.year });
    });
    if (state.treasuryContributors === t && state.view === 'contribuintes') document.getElementById('treasury-declaration-title')?.focus();
  }

  async function runTreasuryQuery(t, run) {
    show('contribuintes', false, false);
    try {
      await run();
    } catch (error) {
      t.error = error.message;
    } finally {
      t.loading = false;
      if (state.treasuryContributors === t && state.view === 'contribuintes') show('contribuintes', false, false);
    }
  }
