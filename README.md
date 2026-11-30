# Polvor - Smart Banner WP Posts

Plugin WordPress para gerenciar banners/CTAs por post e categoria com os shortcodes:

- `[banner_inicio]`
- `[banner_meio]`
- `[banner_fim]`

## O que faz

- Cadastro de banners com nome interno, imagem (biblioteca de mídia ou URL externa), texto alternativo, link, nova aba e `rel="sponsored nofollow"` opcional.
- Segmentação por posts específicos (busca por título/ID, sem limite de quantidade) e por categorias.
- Agendamento opcional por data de início e fim (fuso horário do site).
- Prioridade automática: quando vários banners servem ao mesmo post e posição, vence o mais específico (post > categoria > todos os posts); empates seguem a ordem da lista, que pode ser reorganizada.
- Inserção automática dos shortcodes ao salvar posts, compatível com o editor de blocos (gera blocos `wp:shortcode` válidos) e com o editor clássico.
- Sincronização em lotes para posts antigos, com barra de progresso, sem criar revisões nem alterar a data de modificação.
- Imagens renderizadas com `srcset`, `width`/`height` e carregamento lazy quando vêm da biblioteca de mídia.

## Onde os shortcodes são inseridos

| Shortcode | Com H2 no post | Sem H2 |
| --- | --- | --- |
| `[banner_inicio]` | antes do primeiro H2 | início do conteúdo |
| `[banner_meio]` | antes do H2 central | entre os parágrafos do meio |
| `[banner_fim]` | antes do último H2 | fim do conteúdo |

Shortcodes já presentes no post são respeitados e nunca duplicados.

## Instalação

1. Envie a pasta do plugin para `wp-content/plugins/`.
2. Ative o plugin no WordPress.
3. Acesse **Smart Banners** no menu do admin.

## Uso rápido

1. Clique em **Novo banner**, escolha a imagem, o link e a posição.
2. Opcionalmente, selecione posts/categorias e um período de exibição.
3. Ative o banner e clique em **Salvar alterações**.
4. Para aplicar os shortcodes em conteúdos antigos, use **Sincronizar posts existentes**.

## Para desenvolvedores

O HTML final pode ser alterado pelo filtro `polvor_banner_markup`:

```php
add_filter('polvor_banner_markup', function ($markup, $banner, $position, $post_id) {
    return $markup;
}, 10, 4);
```

## Autor

Lucas Ritter Dias
GitHub: https://github.com/lucaoritterdias
