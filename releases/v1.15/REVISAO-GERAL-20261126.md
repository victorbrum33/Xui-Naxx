# XUI NAXX 1.15 — revisão geral de 26/11/2026

- Corrige o salvamento durante a seleção de todos os canais do filtro: o painel aguarda a coleta concluir ou ser cancelada.
- Campos auxiliares de links e logos deixam de bloquear o formulário nativo quando estão ocultos ou incompletos. A prévia continua validando os valores.
- Logos locais com caminho a partir da raiz, como `/images/canal.png`, passam a ser aceitos na interface, conforme o contrato do servidor.
- Após uma importação concluída, uma nova lista pode reutilizar fontes em outro bouquet. A retomada de falhas parciais continua ignorando lotes já confirmados.

A edição permanece **1.15** (identificação interna **1.15.0**), base XUI **1.5.12**. O pacote preserva os 19 destinos automáticos e os 24 destinos manuais. O aplicador cria backup dos arquivos alterados.

Atualize pelo painel e recarregue a página com **Ctrl+F5**. Para aplicação manual, extraia o ZIP e execute:

```bash
sudo python3 atualizacao/aplicar.py --check
sudo python3 atualizacao/aplicar.py
```

As regressões usam formulários, listas e respostas sintéticas. Não alteram um catálogo real.
