# Pix das contribuições com confirmação automática

Pedido de Hilton (28/11/2026): o app confirma sozinho o dízimo, a oferta ou a doação para a obra, sem o botão "Já fiz o Pix".

## Como funciona

1. A pessoa escolhe a finalidade e o valor. O servidor cria um **Pix próprio** para essa contribuição (cobrança com `txid`, valor travado, validade de 30 minutos).
2. No celular, o botão principal é **Copiar código Pix** e o QR Code fica menor. No computador, o QR Code fica em destaque.
3. Enquanto a tela está aberta, o app pergunta ao servidor a cada 4 segundos, e pergunta na hora quando a pessoa volta do app do banco. O servidor pergunta ao banco (no máximo uma vez a cada 3 segundos por Pix).
4. Pago: aparece **Recebemos sua contribuição** com valor e horário.
5. Quem fecha o app antes: o `api/pix-conferir.php` (Cron a cada 5 minutos) confere os Pix em aberto e manda a notificação "Contribuição recebida" para quem tem conta.
6. Código vencido: "Este Pix expirou" e **Gerar novo Pix** com um toque. Ao reabrir o app com um Pix em aberto, ele volta para a tela de espera.

Sem o modo automático ligado no servidor (ou se o banco falhar), o app usa o Pix da chave CNPJ e o botão "Já fiz o Pix", como antes.

## Modos (`~/nib-app-privado/config.php`, chave `pix`)

| Modo | Onde | O que faz |
|---|---|---|
| sem a chave `pix` | padrão | Fluxo antigo (chave CNPJ + "Já fiz o Pix"). |
| `'pix' => ['modo' => 'simulado']` | só `/app-teste/` (ou servidor local) | Pix fictício e botão "Simular pagamento (teste)". No app oficial esse modo é ignorado. |
| `'pix' => ['modo' => 'sicoob', ...]` | app oficial | API Pix do Sicoob, conta da igreja. |

A demonstração (`/app/?demo`) simula tudo no próprio aparelho, sem servidor.

Configuração do Sicoob (valores reais só no servidor, nunca no Git nem em comentário):

```php
'pix' => [
  'modo' => 'sicoob',
  'client_id' => '...',                 // Portal Developers do Sicoob
  'chave' => '40518758000130',          // chave Pix CNPJ da igreja
  'certificado' => '/home/novaigre/nib-app-privado/pix/certificado.pem',
  'chave_privada' => '/home/novaigre/nib-app-privado/pix/chave.pem',
  'senha_chave' => '',                  // se a chave privada tiver senha
],
```

O Sicoob usa OAuth2 (client credentials) com TLS mútuo: o certificado e-CNPJ A1 da igreja vai em toda chamada (`auth.sicoob.com.br` e `api.sicoob.com.br/pix/api/v2`). O servidor só faz chamadas de saída, o que funciona na hospedagem compartilhada; não depende do aviso (webhook) do banco. Conferir na primeira ligação real: escopos `cob.read cob.write pix.read`, campo do copia e cola (`brcode` ou `pixCopiaECola`) e endereços, pela documentação atual do Portal Developers.

## O que a tesouraria providencia

1. Gerente da cooperativa: liberar a **API Pix (Pix Cobrança)** na conta da igreja e informar por escrito a tarifa por Pix recebido (perguntar sobre isenção para igreja).
2. Certificado **e-CNPJ A1** da igreja (arquivo .pfx e senha).
3. Quem tem o acesso principal do internet banking cria o aplicativo no **Portal Developers do Sicoob**, envia a parte pública do certificado e anota o `client_id`.
4. Certificado e `client_id` chegam ao servidor por canal seguro. O .pfx vira `certificado.pem` + `chave.pem` em `~/nib-app-privado/pix/` (permissão 600).

## Arquivos

- `aplicativo/api/pix-lib.php`: modos, cobrança no Sicoob, situação, notificação.
- `aplicativo/api/pix.php`: `criar`, `status`, `simular` (só teste).
- `aplicativo/api/pix-conferir.php`: Cron (só linha de comando).
- Migração v17 (`api/conta-lib.php`): tabela `nib_pix` (txid, pessoa opcional, tipo, valor, situação, código, horários). Não guarda nome nem CPF de quem pagou.
- Telas: `aplicativo/fonte/js/03-inicio-blocos.js` (funções `pix*`) e `06-navegacao-telas.js`; estilos no fim de `fonte/css/09-pilulas-e-depois.css`.
- Testes: `testes/app-api/api-teste.php`, seção "Pix com confirmação automática".
