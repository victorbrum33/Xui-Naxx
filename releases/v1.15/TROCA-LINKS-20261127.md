# XUI NAXX 1.15 — troca de links e padrão VLC

Em **Ferramentas de canais → Trocar links e DNS**, informe o texto antigo e o novo e gere a prévia. A análise percorre o catálogo em lotes, incluindo canais, filmes e episódios. As fontes são lidas como JSON antes da troca literal, incluindo todos os links de reserva. A interface mostra itens analisados, links previstos e registros inválidos. A gravação exige **Aplicar troca** depois da prévia. Interromper para após o lote confirmado; retomar mantém o mesmo andamento. Alterações concorrentes interrompem o lote, preservando os lotes anteriores. Logos, nomes e bouquets não são campos desta operação.

Os formulários novos e as importações passam a usar **VLC/3.0.20 LibVLC/3.0.20** como User-Agent padrão. Agentes personalizados continuam disponíveis nos formulários. A instalação nova também configura o padrão no banco do painel.

A edição permanece **1.15**, versão interna **1.15.0**, base **1.5.12**. Atualize pelo painel e recarregue com **Ctrl+F5**. Aplicação manual após extrair o ZIP:

```bash
sudo python3 atualizacao/aplicar.py --check
sudo python3 atualizacao/aplicar.py
```

Os destinos permanecem 19 automáticos e 24 manuais, com backup dos arquivos alterados. Os testes de gravação usam catálogos sintéticos; publicar ou instalar o pacote não troca links do catálogo automaticamente.
