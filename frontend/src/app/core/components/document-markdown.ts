import { Component } from '@angular/core';
import { Marked } from 'marked';
const markdown = new Marked({ gfm: true, renderer: { html: () => '', image: () => '', checkbox: ({ checked }) => checked ? '☑ ' : '☐ ' } });
export function renderDocumentMarkdown(source: string): string { return markdown.parse(source, { async: false }); }
@Component({ selector: 'app-markdown-help', standalone: true, template: `        <details class="markdown-help">
          <summary>Comment utiliser le Markdown ?</summary>
          <p>Écrivez les symboles suivants pour mettre en forme votre texte. Laissez une ligne vide entre les paragraphes.</p>
          <dl>
            <dt><code># Titre</code></dt><dd>Grand titre</dd>
            <dt><code>## Sous-titre</code></dt><dd>Sous-titre</dd>
            <dt><code>**Texte**</code></dt><dd><strong>Texte en gras</strong></dd>
            <dt><code>*Texte*</code></dt><dd><em>Texte en italique</em></dd>
            <dt><code>- Élément</code></dt><dd>• Élément de liste</dd>
            <dt><code>1. Élément</code></dt><dd>1. Liste numérotée</dd>
            <dt><code>&gt; Citation</code></dt><dd>Citation</dd>
            <dt><code>---</code></dt><dd>Séparateur</dd>
          </dl>
        </details>`, styles: [`.markdown-help { border: 1px solid rgb(216 180 95 / 25%); padding: .75rem; font-size: .85rem; }
.markdown-help summary { color: #ead39a; cursor: pointer; }
.markdown-help p { margin: .75rem 0; }
.markdown-help dl { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: .4rem .75rem; margin-bottom: 0; }
.markdown-help dd { margin: 0; }
.markdown-help code { overflow-wrap: anywhere; color: #ead39a; }`] })
export class MarkdownHelp {}
