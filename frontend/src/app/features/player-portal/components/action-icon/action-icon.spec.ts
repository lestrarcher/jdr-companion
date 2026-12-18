import { TestBed } from '@angular/core/testing';
import { afterEach, describe, expect, it } from 'vitest';
import { ActionIcon } from './action-icon';
import { defaultActionArtUrl, fallbackActionArtUrl, ruleArtUrl, sectionArtUrl } from './action-art';

describe('Common action art', () => {
  afterEach(() => TestBed.resetTestingModule());

  it('resolves known static icons and leaves unknown rules to the original fallback', () => {
    expect(ruleArtUrl('attack')).toBe('/assets/icons/actions/attack.webp');
    expect(ruleArtUrl('dodge')).toBe('/assets/icons/actions/dodge.png');
    expect(ruleArtUrl('ready')).toBeUndefined();
    expect(ruleArtUrl('toString')).toBeUndefined();
    expect(sectionArtUrl('reaction')).toBe('/assets/icons/actions/reaction.webp');
    expect(sectionArtUrl('speech')).toBeUndefined();
    expect(defaultActionArtUrl('bonus-dash')).toBe('/assets/icons/actions/bonus-dash.webp');
    expect(fallbackActionArtUrl('bonus-dash')).toBe('/assets/icons/actions/dash.webp');
    expect(defaultActionArtUrl('reaction-opportunity')).toBe('/assets/icons/actions/opportunity-attack.webp');
    expect(defaultActionArtUrl('action-object')).toBeUndefined();
  });

  it('switches to the accessible decorative fallback if the image cannot load', () => {
    const fixture = TestBed.createComponent(ActionIcon);
    fixture.componentRef.setInput('src', ruleArtUrl('dodge'));
    fixture.componentRef.setInput('fallback', 'bi-shield');
    fixture.detectChanges();
    const host = fixture.nativeElement as HTMLElement;
    const image = host.querySelector('img')!;
    expect(image.getAttribute('src')).toBe('/assets/icons/actions/dodge.png');
    expect(image.getAttribute('alt')).toBe('');
    image.dispatchEvent(new Event('error'));
    fixture.detectChanges();
    expect(host.querySelector('img')).toBeNull();
    expect(host.querySelector('.bi-shield')).not.toBeNull();
    fixture.componentRef.setInput('src', ruleArtUrl('help'));
    fixture.detectChanges();
    expect(host.querySelector('img')?.getAttribute('src')).toBe('/assets/icons/actions/help.webp');
  });

  it('tries the icon override, then the static variants, before the Bootstrap fallback', () => {
    const fixture = TestBed.createComponent(ActionIcon);
    fixture.componentRef.setInput('src', '/api/reference/icons/image/override.webp');
    fixture.componentRef.setInput('defaultSrc', ruleArtUrl('dash', 'bonus'));
    fixture.componentRef.setInput('fallbackSrc', ruleArtUrl('dash'));
    fixture.componentRef.setInput('fallback', 'bi-lightning-charge');
    fixture.detectChanges();
    const host = fixture.nativeElement as HTMLElement;
    for (const url of ['/api/reference/icons/image/override.webp', '/assets/icons/actions/bonus-dash.webp', '/assets/icons/actions/dash.webp']) {
      const image = host.querySelector('img')!;
      expect(image.getAttribute('src')).toBe(url);
      image.dispatchEvent(new Event('error'));
      fixture.detectChanges();
    }
    expect(host.querySelector('img')).toBeNull();
    expect(host.querySelector('.bi-lightning-charge')).not.toBeNull();
  });

  it('does not request an image for a rule without dedicated art', () => {
    const fixture = TestBed.createComponent(ActionIcon);
    fixture.componentRef.setInput('src', ruleArtUrl('ready'));
    fixture.componentRef.setInput('fallback', 'bi-hourglass');
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('img')).toBeNull();
    expect(fixture.nativeElement.querySelector('.bi-hourglass')).not.toBeNull();
  });
});
