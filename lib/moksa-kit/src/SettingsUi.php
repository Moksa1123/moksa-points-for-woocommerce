<?php

declare( strict_types=1 );

namespace Moksa\Kit;

defined( 'ABSPATH' ) || exit;

/**
 * 共用設定 UI 資產(design system)— the `mowp-` shell CSS + behaviour JS every Moksa plugin's settings
 * screen is built on, aligned with mo-ectools' settings-shell / settings-polish visual language
 * (orange accent headings, iOS-style module toggles, collapsible section cards).
 *
 * It lives here once, so a tweak to the design system reaches every plugin on the next kit sync
 * instead of being hand-carried into each one. Enqueued inline, so there is no asset file and no
 * packaging whitelist.
 *
 * Context-free by design: no options, no textdomain, no plugin identity — just the two strings.
 */
final class SettingsUi {

	/** The shared shell/design-system CSS (class prefix `mowp-`). */
	public static function css(): string {
		return <<<'CSS'
/* The shell was pinned at 1000px, which on the 1920px screens most shop owners actually use left
   roughly 740px of empty page to the right of every table and every editor. It now takes the room
   it is given, up to a ceiling: past ~1500px a wide table stops being easier to read and starts
   being a long walk from the first column to the last.

   Width is given to the things that use it - tables, editors, panels. Running text does NOT get it:
   a 1500px line of prose is genuinely hard to read, so `.mowp-intro p` keeps its own measure below,
   and so does the description under a field. */
.mowp-shell{max-width:1500px}
.mowp-shell .description,.mowp-shell p.description{max-width:820px}
.mowp-shell *{box-sizing:border-box}
.mowp-shell .mowp-intro{position:relative;margin:6px 0 22px;padding:0 0 14px}
.mowp-shell .mowp-intro h1,.mowp-shell .mowp-intro h2{position:relative;display:inline-block;margin:0 0 6px;padding:0;font-size:20px;font-weight:700;color:var(--moksa-text,#0f172a);line-height:1.3}
.mowp-shell .mowp-intro h1::after,.mowp-shell .mowp-intro h2::after{content:"";position:absolute;left:0;bottom:-8px;width:100%;height:2px;background:linear-gradient(90deg,var(--moksa-accent,#f97316) 0%,rgba(249,115,22,0) 100%);border-radius:1px}
.mowp-shell .mowp-intro h1{margin:0 0 6px;padding:0;font-weight:700}.mowp-shell .mowp-intro p{margin:14px 0 0;color:var(--moksa-text-muted,#64748b);font-size:13.5px;line-height:1.6;max-width:760px}
.js .mowp-shell .mowp-pane.is-inactive{display:none}
.no-js .mowp-shell .mowp-tabs{display:none}
.mowp-shell .mowp-tabs{display:flex;flex-wrap:wrap;gap:6px;margin:0 0 20px;padding:0;border:0}
.mowp-shell .mowp-tabs .nav-tab{margin:0;padding:7px 15px;border:1px solid var(--moksa-border,#e2e8f0);border-radius:999px;background:#fff;color:#475569;font-size:13px;font-weight:500;line-height:1.4;box-shadow:none}
.mowp-shell .mowp-tabs .nav-tab:hover{background:#f8fafc;color:#1d2327}
.mowp-shell .mowp-tabs .nav-tab-active,.mowp-shell .mowp-tabs .nav-tab-active:hover{background:var(--moksa-admin,#2271b1);border-color:var(--moksa-admin,#2271b1);color:#fff}
.mowp-shell .mowp-category{margin:0 0 26px}
.mowp-shell .mowp-category__title{margin:0 0 12px;font-size:12px;font-weight:600;text-transform:uppercase;letter-spacing:.05em;color:var(--moksa-text-muted,#64748b)}
.mowp-shell .mowp-list{display:grid;gap:10px;grid-template-columns:1fr}
.mowp-shell .mowp-card{display:grid;grid-template-columns:1fr auto;align-items:center;gap:18px;padding:15px 18px;background:#fff;border:1px solid var(--moksa-border,#e2e8f0);border-radius:8px;transition:border-color .15s ease,box-shadow .15s ease}
.mowp-shell .mowp-card.is-on{border-color:var(--moksa-admin,#2271b1);box-shadow:0 0 0 1px var(--moksa-admin,#2271b1) inset}
.mowp-shell .mowp-card__main{min-width:0}
.mowp-shell .mowp-card__head{display:flex;align-items:baseline;flex-wrap:wrap;gap:10px}
.mowp-shell .mowp-card__name{font-size:15px;font-weight:600;color:#1d2327}
.mowp-shell .mowp-card__tagline{font-size:12px;color:var(--moksa-text-muted,#64748b);line-height:1.5;margin-top:3px}
.mowp-shell .mowp-card__methods{margin-top:8px;display:flex;flex-wrap:wrap;gap:4px}
.mowp-shell .mowp-chip{display:inline-block;padding:2px 9px;background:var(--moksa-surface-alt,#f1f5f9);color:#334155;border-radius:11px;font-size:11px;line-height:18px}
.mowp-shell .mowp-card__action{display:flex;align-items:center;gap:14px}
.mowp-shell .mowp-link{color:var(--moksa-admin,#2271b1);text-decoration:none;font-size:12px;white-space:nowrap;cursor:pointer}
.mowp-shell .mowp-link:hover{text-decoration:underline}
.mowp-shell .mowp-toggle{position:relative;display:inline-block;width:40px;height:22px;flex:0 0 auto;margin:0}
.mowp-shell .mowp-toggle input{opacity:0;width:0;height:0;position:absolute}
.mowp-shell .mowp-toggle__slider{position:absolute;cursor:pointer;inset:0;background:#c3c4c7;border-radius:22px;transition:background .15s ease}
.mowp-shell .mowp-toggle__slider::before{content:"";position:absolute;height:16px;width:16px;left:3px;top:3px;background:#fff;border-radius:50%;transition:transform .15s ease;box-shadow:0 1px 2px rgba(0,0,0,.15)}
.mowp-shell .mowp-toggle input:checked + .mowp-toggle__slider{background:var(--moksa-admin,#2271b1)}
.mowp-shell .mowp-toggle input:checked + .mowp-toggle__slider::before{transform:translateX(18px)}
.mowp-shell .mowp-toggle input:focus-visible + .mowp-toggle__slider{outline:2px solid var(--moksa-admin,#2271b1);outline-offset:2px}
.mowp-shell .mowp-section-card{margin:0 0 16px;background:#fff;border:1px solid #e5e7eb;border-radius:8px;overflow:hidden}
.mowp-shell .mowp-section-card__head{position:relative;padding:14px 44px 14px 22px;margin:0;background:linear-gradient(180deg,#f8fafc 0%,var(--moksa-surface-alt,#f1f5f9) 100%);border-bottom:1px solid #e5e7eb;cursor:pointer;user-select:none;transition:background .15s ease}
.mowp-shell .mowp-section-card__head:hover{background:linear-gradient(180deg,var(--moksa-surface-alt,#f1f5f9) 0%,var(--moksa-border,#e2e8f0) 100%)}
.mowp-shell .mowp-section-card__title{position:relative;display:inline-block;font-size:14px;font-weight:600;color:var(--moksa-text,#0f172a);line-height:1.4}
.mowp-shell .mowp-section-card__title::after{content:"";position:absolute;left:0;bottom:-6px;width:100%;height:2px;background:linear-gradient(90deg,var(--moksa-accent,#f97316) 0%,rgba(249,115,22,0) 100%)}
.mowp-shell .mowp-section-card__chev{position:absolute;right:20px;top:50%;width:8px;height:8px;border:solid var(--moksa-text-muted,#64748b);border-width:0 2px 2px 0;transform:translateY(-50%) rotate(45deg);margin-top:-3px;transition:transform .2s ease}
.mowp-shell .mowp-section-card.is-collapsed .mowp-section-card__head{border-bottom:0}
.mowp-shell .mowp-section-card.is-collapsed .mowp-section-card__chev{transform:translateY(-50%) rotate(-45deg);margin-top:0}
.mowp-shell .mowp-section-card.is-collapsed .mowp-section-card__title::after{display:none}
.mowp-shell .mowp-section-card.is-collapsed .mowp-section-card__body{display:none}
.mowp-shell .mowp-section-card__desc{margin:0;padding:10px 22px 2px;color:#475569;font-size:13px;line-height:1.55}
.mowp-shell .mowp-section-card__body{padding:6px 0 2px}
.mowp-shell .mowp-section-card .mowp-list{gap:0}
.mowp-shell .mowp-section-card .mowp-card{border:0;border-bottom:1px solid var(--moksa-surface-alt,#f1f5f9);border-radius:0;box-shadow:none;padding:13px 22px}
.mowp-shell .mowp-section-card .mowp-card:last-child{border-bottom:0}
.mowp-shell .mowp-section-card .mowp-card.is-on{box-shadow:none;background:#fbfdff}
.mowp-shell .mowp-field{padding:13px 22px;border-bottom:1px solid var(--moksa-surface-alt,#f1f5f9)}
.mowp-shell .mowp-field:last-child{border-bottom:0}
.mowp-shell .mowp-field__label{display:block;font-size:14px;font-weight:600;color:#1d2327}
.mowp-shell .mowp-field__desc{display:block;margin:2px 0 8px;color:var(--moksa-text-muted,#64748b);font-size:12px;line-height:1.55}
.mowp-shell .mowp-field input[type=text],.mowp-shell .mowp-field input[type=number],.mowp-shell .mowp-field input[type=url],.mowp-shell .mowp-field input[type=email],.mowp-shell .mowp-field select,.mowp-shell .mowp-field textarea{max-width:420px;width:100%}
.mowp-shell .mowp-field textarea{min-height:88px;font-family:inherit}
.mowp-shell .mowp-field input[type=color]{width:56px;height:34px;padding:2px;vertical-align:middle}
.mowp-shell .mowp-field--number input[type=number]{max-width:160px}
.mowp-shell .mowp-section-card table.form-table{margin:0}
.mowp-shell .mowp-section-card table.form-table th{padding-left:22px}
.mowp-shell .mowp-save{margin:22px 0 8px}
.mowp-shell .mowp-note{margin:0 0 14px;padding:10px 14px;border-radius:6px;font-size:13px;line-height:1.5}
.mowp-shell .mowp-note--warn{background:#fef9e7;border:1px solid #f5e0a3;color:#8a6d1f}
@media (max-width:782px){.mowp-shell .mowp-card{grid-template-columns:1fr auto;padding:13px 14px}.mowp-shell .mowp-section-card__head{padding:13px 40px 13px 16px}.mowp-shell .mowp-field,.mowp-shell .mowp-section-card .mowp-card{padding-left:16px;padding-right:16px}}
.mowp-shell .mowp-tiles{display:grid;grid-template-columns:repeat(auto-fill,minmax(180px,1fr));gap:14px;margin:0 0 22px}
.mowp-shell .mowp-tile{background:#fff;border:1px solid var(--moksa-border,#e2e8f0);border-radius:8px;padding:16px 20px}
.mowp-shell .mowp-tile__num{font-size:26px;font-weight:700;color:var(--moksa-text,#0f172a);line-height:1.2}
.mowp-shell .mowp-tile__label{color:var(--moksa-text-muted,#64748b);font-size:12.5px;margin-top:3px}
.mowp-shell .mowp-panels{display:flex;gap:16px;flex-wrap:wrap;margin:0 0 22px}
.mowp-shell .mowp-panel{background:#fff;border:1px solid var(--moksa-border,#e2e8f0);border-radius:8px;overflow:hidden;flex:1 1 300px;min-width:280px;align-self:flex-start}
.mowp-shell .mowp-panel--wide{flex-basis:100%}
.mowp-shell .mowp-panel__head{padding:12px 18px;background:linear-gradient(180deg,#f8fafc 0%,var(--moksa-surface-alt,#f1f5f9) 100%);border-bottom:1px solid #e5e7eb;font-size:13.5px;font-weight:600;color:var(--moksa-text,#0f172a)}
.mowp-shell .mowp-panel__body{padding:14px 18px}
.mowp-shell .mowp-panel__legend{color:var(--moksa-text-muted,#64748b);font-size:12px;margin-bottom:8px;display:flex;flex-wrap:wrap;gap:12px;align-items:center}
.mowp-shell .mowp-panel__empty{color:var(--moksa-text-muted,#64748b);font-size:13px;margin:2px 0 0}
.mowp-shell .mowp-datatable{width:100%;border-collapse:collapse;font-size:13px}
.mowp-shell .mowp-datatable td{padding:5px 10px 5px 0;border-bottom:1px solid var(--moksa-surface-alt,#f1f5f9)}
.mowp-shell .mowp-datatable tr:last-child td{border-bottom:0}
.mowp-shell .mowp-datatable .num{text-align:right;font-variant-numeric:tabular-nums;font-weight:600;color:var(--moksa-text,#0f172a)}
.mowp-shell .mowp-datatable code{background:var(--moksa-surface-alt,#f1f5f9);color:#334155;border-radius:4px;padding:1px 6px;font-size:11.5px}
.mowp-shell .mowp-bar{background:#eef2f7;border-radius:4px;height:8px;width:110px;display:inline-block;vertical-align:middle;overflow:hidden}
.mowp-shell .mowp-bar__fill{background:var(--moksa-admin,#2271b1);height:100%;border-radius:4px}
.mowp-shell .mowp-linkcards{display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:14px;margin:6px 0 0}
.mowp-shell .mowp-linkcard{display:block;background:#fff;border:1px solid var(--moksa-border,#e2e8f0);border-radius:8px;padding:16px 20px;text-decoration:none;color:inherit;transition:border-color .15s ease,box-shadow .15s ease}
.mowp-shell .mowp-linkcard:hover{border-color:var(--moksa-admin,#2271b1);box-shadow:0 1px 3px rgba(0,0,0,.08)}
.mowp-shell .mowp-linkcard__t{display:block;font-size:14.5px;font-weight:600;color:var(--moksa-admin,#2271b1)}
.mowp-shell .mowp-linkcard__d{display:block;color:var(--moksa-text-muted,#64748b);font-size:12.5px;margin-top:4px}
.mowp-shell .mowp-callout{background:#fff;border:1px solid var(--moksa-border,#e2e8f0);border-left:4px solid var(--moksa-accent,#f97316);border-radius:8px;padding:14px 20px;margin:0 0 22px;max-width:760px}
.mowp-shell .mowp-callout__title{font-size:14px;font-weight:600;color:var(--moksa-text,#0f172a)}
.mowp-shell .mowp-callout ol{margin:8px 0 6px 20px}
.mowp-shell .mowp-callout li{margin:4px 0}
.mowp-shell .mowp-callout__done{color:#1a7f37;font-weight:600}
.mowp-shell .mowp-callout__doletext{color:var(--moksa-text-muted,#64748b)}
.mowp-shell h2.mowp-h2{margin:2px 0 12px;font-size:15px;font-weight:700;color:var(--moksa-text,#0f172a)}
.mowp-shell .mowp-row{display:grid;grid-template-columns:minmax(0,1fr);gap:6px 32px;align-items:start;padding:14px 20px;border-top:1px solid var(--moksa-surface-alt,#f1f5f9)}
@media (min-width:1100px){.mowp-shell .mowp-row{grid-template-columns:minmax(200px,260px) minmax(0,640px)}}
.mowp-shell .mowp-row__label{padding-top:6px;font-weight:600;color:var(--moksa-text,#0f172a)}
.mowp-shell .mowp-row__label label{font-weight:600}
.mowp-shell .mowp-row__desc{margin:6px 0 0;font-size:13px;line-height:1.5;color:#50575e}
.mowp-shell .mowp-more{margin-top:4px;font-size:13px;line-height:1.5;color:#50575e}
.mowp-shell .mowp-more>summary{cursor:pointer;color:var(--moksa-admin,#2271b1)}
.mowp-shell [data-depends]{margin-left:24px;border-left:2px solid var(--moksa-border,#e2e8f0)}
.mowp-shell [data-depends].is-inactive{opacity:.55}
.mowp-shell .mowp-lazy>summary{cursor:pointer;font-weight:600;padding:8px 0}
.mowp-shell .mowp-lazy__state{color:var(--moksa-text-muted,#64748b);font-size:13px}
.mowp-shell .mowp-section-card__status{display:inline-block;margin-left:10px;padding:1px 10px;border-radius:999px;background:var(--moksa-surface-alt,#f1f5f9);color:#50575e;font-size:12px;font-weight:500;line-height:1.7;vertical-align:1px}
.mowp-shell .mowp-section-card.is-all-off .mowp-section-card__status{background:transparent;border:1px solid var(--moksa-border,#e2e8f0)}
.mowp-shell .mowp-search{margin:0 0 16px}
.mowp-shell .mowp-search__input{width:100%;max-width:420px;min-height:36px;padding:4px 12px;border:1px solid var(--moksa-border,#e2e8f0);border-radius:8px;font-size:14px}
.mowp-shell .mowp-search__empty{margin:12px 0;color:#50575e}
.mowp-shell.is-searching [data-pane]{display:block!important}
.mowp-shell.is-searching .mowp-tabs{opacity:.45;pointer-events:none}
.mowp-shell .is-search-hidden,.mowp-shell .is-search-miss{display:none!important}
.mowp-shell .mowp-toc{display:none}
@media (min-width:1280px){.mowp-shell.has-toc{position:relative;padding-left:224px}.mowp-shell.has-toc .mowp-toc{display:block;position:absolute;left:0;top:0;bottom:0;width:200px}.mowp-shell .mowp-toc__inner{position:sticky;top:48px}}
.mowp-shell .mowp-toc__title{margin:0 0 8px;font-weight:600;color:var(--moksa-text,#0f172a)}
.mowp-shell .mowp-toc ul{margin:0;padding:0;list-style:none}
.mowp-shell .mowp-toc li{margin:0}
.mowp-shell .mowp-toc a{display:block;padding:6px 10px;border-radius:6px;color:#50575e;font-size:13px;text-decoration:none}
.mowp-shell .mowp-toc a:hover,.mowp-shell .mowp-toc a:focus{background:var(--moksa-surface-alt,#f1f5f9);color:var(--moksa-text,#0f172a)}
.mowp-shell .mowp-inline{display:inline-flex;flex-wrap:wrap;align-items:center;gap:6px}
.mowp-shell .mowp-inline input[type=number],.mowp-shell .mowp-inline input[type=text]{width:80px}
.mowp-shell .mowp-empty{padding:24px;border:1px dashed var(--moksa-border,#e2e8f0);border-radius:8px;color:#50575e;text-align:center}
.mowp-shell .mowp-empty p{margin:0 0 8px}
.mowp-shell .mowp-repeater__row{display:flex;flex-wrap:wrap;align-items:center;gap:8px;margin:0 0 8px}
.mowp-shell .mowp-repeater__row input[type=number]{width:96px}
@media (prefers-reduced-motion:reduce){.mowp-shell *{transition:none!important;animation:none!important}}
CSS;
	}

	/** The shared behaviour JS: collapsible section-cards (localStorage) + optional pill tabs + jump links. */
	public static function js(): string {
		$js = <<<'JS'
(function(){
	function ready(fn){ if(document.readyState!=='loading'){ fn(); } else { document.addEventListener('DOMContentLoaded', fn); } }
	ready(function(){
		var shell = document.querySelector('.mowp-shell');
		if(!shell){ return; }
		var ns  = shell.getAttribute('data-ns') || 'moksa';
		var KEY = 'moksa_set_collapsed_' + ns;
		function load(){ try{ return JSON.parse(localStorage.getItem(KEY)) || {}; }catch(e){ return {}; } }
		function save(s){ try{ localStorage.setItem(KEY, JSON.stringify(s)); }catch(e){} }
		var state = load();
		shell.querySelectorAll('.mowp-section-card').forEach(function(card){
			var head = card.querySelector('.mowp-section-card__head');
			if(!head){ return; }
			var t   = card.querySelector('.mowp-section-card__title');
			var key = (card.getAttribute('data-key') || (t ? t.textContent : '') || '').trim();
			if(Object.prototype.hasOwnProperty.call(state, key)){ card.classList.toggle('is-collapsed', !!state[key]); }
			head.setAttribute('role','button');
			head.setAttribute('tabindex','0');
			head.setAttribute('aria-expanded', card.classList.contains('is-collapsed') ? 'false' : 'true');
			function toggle(){
				card.classList.toggle('is-collapsed');
				var c = card.classList.contains('is-collapsed');
				head.setAttribute('aria-expanded', c ? 'false' : 'true');
				var st = load(); st[key] = c ? 1 : 0; save(st);
			}
			head.addEventListener('click', toggle);
			head.addEventListener('keydown', function(e){ if(e.key === 'Enter' || e.key === ' '){ e.preventDefault(); toggle(); } });
		});
		var tabs = shell.querySelectorAll('.mowp-tabs .nav-tab');
		function activate(slug){
			tabs.forEach(function(t){ t.classList.toggle('nav-tab-active', t.getAttribute('data-tab') === slug); });
			shell.querySelectorAll('[data-pane]').forEach(function(p){ var on = p.getAttribute('data-pane') === slug; p.style.display = on ? '' : 'none'; p.classList.toggle('is-inactive', !on); });
		}
		if(tabs.length){
			tabs.forEach(function(t){ t.addEventListener('click', function(e){ e.preventDefault(); activate(t.getAttribute('data-tab')); }); });
			var firstTab = shell.querySelector('.mowp-tabs .nav-tab-active') || tabs[0];
			if(firstTab){ activate(firstTab.getAttribute('data-tab')); }
		}
		shell.querySelectorAll('.mowp-jump').forEach(function(a){
			a.addEventListener('click', function(e){
				e.preventDefault();
				var id = a.getAttribute('data-target');
				if(!id){ return; }
				var target = document.getElementById(id);
				if(!target){ return; }
				var pane = target.closest ? target.closest('[data-pane]') : null;
				if(pane && tabs.length){ activate(pane.getAttribute('data-pane')); }
				target.classList.remove('is-collapsed');
				if(target.scrollIntoView){ target.scrollIntoView({ behavior:'smooth', block:'start' }); }
			});
		});
		var dependents = shell.querySelectorAll('[data-depends]');
		function syncDepends(){
			dependents.forEach(function(row){
				var name = row.getAttribute('data-depends');
				var ctl = document.getElementById(name) || shell.querySelector('[name="' + (window.CSS && CSS.escape ? CSS.escape(name) : name) + '"]');
				var on = !!ctl && (ctl.type === 'checkbox' ? ctl.checked : ( ctl.value !== '' && ctl.value !== 'no' ));
				row.classList.toggle('is-inactive', !on);
				row.setAttribute('aria-disabled', on ? 'false' : 'true');
			});
		}
		if(dependents.length){
			shell.addEventListener('change', syncDepends);
			syncDepends();
		}
	});
})();
JS;
		return $js . self::js_extras();
	}

	/**
	 * One settings row: name on the left, control and description on the right (one column on
	 * narrow screens).
	 *
	 * `$label_html` and `$control_html` are markup the caller has already escaped; the description
	 * is plain text and escaped here. `$attrs` adds attributes to the row, e.g. `data-depends`
	 * (the toggle this row belongs to) or `data-controls`.
	 *
	 * @param string               $label_html   Escaped label markup.
	 * @param string               $control_html Escaped control markup.
	 * @param string               $desc         Plain-text description.
	 * @param array<string,string> $attrs        Extra row attributes.
	 */
	public static function row( string $label_html, string $control_html, string $desc = '', array $attrs = array() ): string {
		$extra = '';
		foreach ( $attrs as $name => $value ) {
			$name = strtolower( (string) $name );
			if ( 1 !== preg_match( '/^(?:id|data-[a-z0-9-]+)$/', $name ) ) {
				continue;
			}
			$extra .= ' ' . $name . '="' . esc_attr( (string) $value ) . '"';
		}
		return '<div class="mowp-row"' . $extra . '>'
			. '<div class="mowp-row__label">' . $label_html . '</div>'
			. '<div class="mowp-row__control">' . $control_html
			. ( '' !== $desc ? '<p class="mowp-row__desc">' . esc_html( $desc ) . '</p>' : '' )
			. '</div></div>';
	}

	/**
	 * Several controls read as one sentence, e.g. "[1] points per NT$ [10]".
	 *
	 * `$template` is the plugin's translated sentence with numbered placeholders (`%1$s`, `%2$s`…);
	 * each is replaced by the matching entry of `$controls_html` (markup the caller has already
	 * escaped). The words around them are escaped here. Each control stays its own setting.
	 *
	 * @param string            $template      Translated sentence with %1$s-style placeholders.
	 * @param array<int,string> $controls_html Escaped control markup, in placeholder order (1-based).
	 */
	public static function inline( string $template, array $controls_html ): string {
		$controls = array_values( $controls_html );
		$parts    = preg_split( '/%(\d+)\$s/', $template, -1, PREG_SPLIT_DELIM_CAPTURE );
		$out      = '';
		foreach ( (array) $parts as $i => $part ) {
			if ( 1 === $i % 2 ) {
				$out .= $controls[ (int) $part - 1 ] ?? '';
			} else {
				$out .= esc_html( $part );
			}
		}
		return '<span class="mowp-inline">' . $out . '</span>';
	}

	/**
	 * A list of rows the user can add to and remove from (role multipliers, spend tiers…).
	 *
	 * Rows are the plugin's escaped markup with inputs named `<id>[<row>][<column>]` and a
	 * `button.mowp-repeater__del`; `$template_html` is one empty row using `__i__` as the row key.
	 * The kit adds rows from the template and removes them; the field is saved as a `rows` field.
	 *
	 * @param string            $id            Field id (option name).
	 * @param array<int,string> $rows_html     Escaped markup of the current rows.
	 * @param string            $template_html Escaped markup of one empty row with `__i__`.
	 * @param string            $add_label     Plain-text label of the add button.
	 */
	public static function repeater( string $id, array $rows_html, string $template_html, string $add_label ): string {
		return '<div class="mowp-repeater" data-moksa-rows="' . esc_attr( $id ) . '">'
			. '<input type="hidden" name="' . esc_attr( $id . '__present' ) . '" value="1">'
			. '<div class="mowp-repeater__rows">' . implode( '', $rows_html ) . '</div>'
			. '<template class="mowp-repeater__tpl">' . $template_html . '</template>'
			. '<button type="button" class="button mowp-repeater__add">' . esc_html( $add_label ) . '</button></div>';
	}

	/**
	 * A section that loads only when opened (moksa-kit `lazy_cb` field on a kit screen).
	 *
	 * @param string $field_id Registered field id with a lazy_cb.
	 * @param string $summary  Plain-text label of the toggle.
	 * @param bool   $open     Start open (loads at once).
	 */
	public static function lazy( string $field_id, string $summary, bool $open = false ): string {
		return '<details class="mowp-lazy" data-moksa-lazy="' . esc_attr( $field_id ) . '"' . ( $open ? ' open' : '' ) . '>'
			. '<summary>' . esc_html( $summary ) . '</summary><div class="mowp-lazy__body"></div></details>';
	}

	/**
	 * An empty state: what is going on, and optionally the next step.
	 *
	 * @param string $text        Plain-text sentence.
	 * @param string $action_html Escaped link or button markup, optional.
	 */
	public static function empty_state( string $text, string $action_html = '' ): string {
		return '<div class="mowp-empty"><p>' . esc_html( $text ) . '</p>' . ( '' !== $action_html ? '<p>' . $action_html . '</p>' : '' ) . '</div>';
	}

	/**
	 * Opt-in page helpers, switched on by attributes the plugin prints:
	 *  - `.mowp-shell[data-moksa-search]`: a search box over every tab (`data-moksa-search` is the
	 *    box label, `data-moksa-search-empty` the "no match" sentence); `/` focuses it, Esc clears.
	 *  - `.mowp-shell[data-moksa-toc]`: on wide screens a list of the current tab's sections at the
	 *    side (`data-moksa-toc` is its heading).
	 *  - `.mowp-section-card[data-status]`: a short state shown next to the title even when folded;
	 *    `data-status-template` ("%1$d of %2$d on") counts the card's switches live instead.
	 */
	private static function js_extras(): string {
		return <<<'JS'
(function(){
	function ready(fn){ if(document.readyState!=='loading'){ fn(); } else { document.addEventListener('DOMContentLoaded', fn); } }
	ready(function(){
		var shell = document.querySelector('.mowp-shell');
		if(!shell){ return; }
		var cards = Array.prototype.slice.call(shell.querySelectorAll('.mowp-section-card'));
		function titleOf(card){ var t = card.querySelector('.mowp-section-card__title'); return t ? t.textContent.trim() : ''; }
		function paneOf(el){ return el.closest ? el.closest('[data-pane]') : null; }
		function activePane(){
			var t = shell.querySelector('.mowp-tabs .nav-tab-active');
			return t ? t.getAttribute('data-tab') : null;
		}
		function showPane(slug){
			var tab = slug ? shell.querySelector('.mowp-tabs [data-tab="' + (window.CSS && CSS.escape ? CSS.escape(slug) : slug) + '"]') : null;
			if(tab && !tab.classList.contains('nav-tab-active')){ tab.click(); }
		}

		/* card status */
		cards.forEach(function(card){
			var head = card.querySelector('.mowp-section-card__head');
			if(!head || (!card.hasAttribute('data-status') && !card.hasAttribute('data-status-template'))){ return; }
			var badge = document.createElement('span');
			badge.className = 'mowp-section-card__status';
			var chev = head.querySelector('.mowp-section-card__chev');
			head.insertBefore(badge, chev || null);
			function update(){
				var tpl = card.getAttribute('data-status-template');
				if(tpl){
					var boxes = card.querySelectorAll('.mowp-toggle input[type=checkbox], .mowp-card input[type=checkbox]');
					var on = 0;
					boxes.forEach(function(b){ if(b.checked){ on++; } });
					badge.textContent = tpl.replace('%1$d', String(on)).replace('%2$d', String(boxes.length));
					card.classList.toggle('is-all-off', boxes.length > 0 && on === 0);
				} else {
					badge.textContent = card.getAttribute('data-status') || '';
				}
			}
			update();
			card.addEventListener('change', update);
		});

		/* table of contents */
		var tocLabel = shell.getAttribute('data-moksa-toc');
		var toc = null;
		function buildToc(){
			if(!toc){ return; }
			var list = toc.querySelector('ul');
			list.textContent = '';
			var slug = activePane();
			cards.forEach(function(card){
				var pane = paneOf(card);
				if(!shell.classList.contains('is-searching') && slug && pane && pane.getAttribute('data-pane') !== slug){ return; }
				if(card.classList.contains('is-search-hidden')){ return; }
				var li = document.createElement('li');
				var a = document.createElement('a');
				a.href = '#';
				a.textContent = titleOf(card);
				a.addEventListener('click', function(e){
					e.preventDefault();
					if(pane){ showPane(pane.getAttribute('data-pane')); }
					card.classList.remove('is-collapsed');
					var head = card.querySelector('.mowp-section-card__head');
					if(head){ head.setAttribute('aria-expanded', 'true'); }
					card.scrollIntoView({ block: 'start', behavior: 'smooth' });
				});
				li.appendChild(a);
				list.appendChild(li);
			});
			/* A list with one entry only repeats the tab, so the side column is left out. */
			shell.classList.toggle('has-toc', list.children.length > 1);
		}
		if(tocLabel !== null && cards.length){
			toc = document.createElement('nav');
			toc.className = 'mowp-toc';
			toc.setAttribute('aria-label', tocLabel);
			var inner = document.createElement('div');
			inner.className = 'mowp-toc__inner';
			var h = document.createElement('p');
			h.className = 'mowp-toc__title';
			h.textContent = tocLabel;
			inner.appendChild(h);
			inner.appendChild(document.createElement('ul'));
			toc.appendChild(inner);
			shell.insertBefore(toc, shell.firstChild);
			buildToc();
			shell.querySelectorAll('.mowp-tabs .nav-tab').forEach(function(t){ t.addEventListener('click', function(){ setTimeout(buildToc, 0); }); });
		}

		/* row lists */
		var rowSeq = 0;
		shell.querySelectorAll('.mowp-repeater').forEach(function(rep){
			var list = rep.querySelector('.mowp-repeater__rows');
			var tpl  = rep.querySelector('template.mowp-repeater__tpl');
			function changed(){ rep.dispatchEvent(new Event('change', { bubbles: true })); }
			rep.addEventListener('click', function(e){
				var del = e.target.closest ? e.target.closest('.mowp-repeater__del') : null;
				if(del && rep.contains(del)){
					e.preventDefault();
					var row = del.closest('.mowp-repeater__row');
					if(row){ row.parentNode.removeChild(row); changed(); }
					return;
				}
				var add = e.target.closest ? e.target.closest('.mowp-repeater__add') : null;
				if(add && rep.contains(add) && tpl && list){
					e.preventDefault();
					rowSeq++;
					var key = 'n' + Date.now().toString(36) + rowSeq;
					var box = document.createElement('div');
					box.innerHTML = tpl.innerHTML.split('__i__').join(key);
					while(box.firstChild){ list.appendChild(box.firstChild); }
					var first = list.lastElementChild ? list.lastElementChild.querySelector('input,select,textarea') : null;
					if(first){ first.focus(); }
					changed();
				}
			});
		});

		/* search */
		var searchLabel = shell.getAttribute('data-moksa-search');
		if(searchLabel === null){ return; }
		var wrap = document.createElement('div');
		wrap.className = 'mowp-search';
		var input = document.createElement('input');
		input.type = 'search';
		input.className = 'mowp-search__input';
		input.setAttribute('aria-label', searchLabel);
		input.placeholder = searchLabel;
		var empty = document.createElement('p');
		empty.className = 'mowp-search__empty';
		empty.hidden = true;
		empty.textContent = shell.getAttribute('data-moksa-search-empty') || '';
		wrap.appendChild(input);
		wrap.appendChild(empty);
		var anchor = shell.querySelector('.mowp-tabs') || shell.querySelector('[data-pane]') || (cards[0] || null);
		if(anchor && anchor.parentNode){ anchor.parentNode.insertBefore(wrap, anchor); } else { shell.insertBefore(wrap, shell.firstChild); }

		var rowSel = '.mowp-card, .mowp-field, .mowp-row';
		var saved = null;
		function reset(){
			cards.forEach(function(card){ card.classList.remove('is-search-hidden'); });
			shell.querySelectorAll('.is-search-miss').forEach(function(r){ r.classList.remove('is-search-miss'); });
			shell.classList.remove('is-searching');
			empty.hidden = true;
			if(saved){
				cards.forEach(function(card, i){ card.classList.toggle('is-collapsed', saved.collapsed[i]); });
				showPane(saved.pane);
				saved = null;
			}
			buildToc();
		}
		function run(){
			var q = input.value.trim().toLowerCase();
			if(q === ''){ reset(); return; }
			if(!saved){ saved = { pane: activePane(), collapsed: cards.map(function(c){ return c.classList.contains('is-collapsed'); }) }; }
			shell.classList.add('is-searching');
			var hits = 0;
			cards.forEach(function(card){
				var titleHit = titleOf(card).toLowerCase().indexOf(q) !== -1;
				var rows = card.querySelectorAll(rowSel);
				var any = titleHit;
				rows.forEach(function(r){
					var hit = titleHit || r.textContent.toLowerCase().indexOf(q) !== -1;
					r.classList.toggle('is-search-miss', !hit);
					if(hit){ any = true; }
				});
				card.classList.toggle('is-search-hidden', !any);
				if(any){ card.classList.remove('is-collapsed'); hits++; }
			});
			empty.hidden = hits !== 0;
			buildToc();
		}
		var timer = null;
		input.addEventListener('input', function(){ clearTimeout(timer); timer = setTimeout(run, 120); });
		input.addEventListener('keydown', function(e){
			if(e.key === 'Escape'){ input.value = ''; reset(); }
			if(e.key === 'Enter'){ e.preventDefault(); }
		});
		document.addEventListener('keydown', function(e){
			if(e.key !== '/' || e.ctrlKey || e.metaKey || e.altKey){ return; }
			var t = e.target;
			if(t && (t.isContentEditable || /^(input|textarea|select)$/i.test(t.tagName))){ return; }
			e.preventDefault();
			input.focus();
		});
	});
})();
JS;
	}
}
