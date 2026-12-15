import { TestBed } from '@angular/core/testing';
import { describe, it, expect, vi } from 'vitest';
import { CharacterResources } from './character-resources';
import { CharacterStateService } from '@core/services/character-state.service';
import { provideHttpClient } from '@angular/common/http';

describe('Tinkering resource controls', () => {
  it('updates the projected resource icon without changing its counter', async () => {
    TestBed.configureTestingModule({providers:[provideHttpClient(), {provide:CharacterStateService,useValue:{adjustResource:vi.fn()}}]});
    const fixture = TestBed.createComponent(CharacterResources);
    const resource = {id:'fixture-power',name:'Power',currentValue:1,maximumValue:2,resetPeriod:'long-rest',iconId:12,iconUrl:'/api/reference/icons/image/fire.png'};
    fixture.componentRef.setInput('resources', [resource]);
    await fixture.whenStable();
    expect(fixture.nativeElement.querySelector('img')?.getAttribute('src')).toBe(resource.iconUrl);
    fixture.componentRef.setInput('resources', [{...resource, iconId:13, iconUrl:'/api/reference/icons/image/cold.png'}]);
    await fixture.whenStable();
    expect(fixture.nativeElement.querySelector('img')?.getAttribute('src')).toBe('/api/reference/icons/image/cold.png');
    expect(fixture.nativeElement.querySelector('.counter').textContent.replace(/\s+/g,'')).toContain('1/2');
  });
  it('shows the ordinary counter, allows both directions and disables all edits in readonly mode', async () => {
    const adjustResource = vi.fn();
    TestBed.configureTestingModule({providers:[{provide:CharacterStateService,useValue:{adjustResource}}]});
    const fixture = TestBed.createComponent(CharacterResources);
    fixture.componentRef.setInput('resources',[{id:'magical-tinkering',name:'Bricolages magiques',currentValue:2,maximumValue:3,resetPeriod:'manual',allowManualIncrease:true}]);
    await fixture.whenStable();
    expect(fixture.nativeElement.textContent).toContain('Bricolages magiques');
    expect(fixture.nativeElement.querySelector('.counter').textContent.replace(/\s+/g,'')).toContain('2/3');
    const buttons = fixture.nativeElement.querySelectorAll('.counter button');
    buttons[0].click(); buttons[1].click();
    expect(adjustResource.mock.calls).toEqual([['magical-tinkering',-1],['magical-tinkering',1]]);
    fixture.componentRef.setInput('readonly',true); await fixture.whenStable();
    expect([...buttons].every((button:any)=>button.disabled)).toBe(true);
    buttons[0].click(); buttons[1].click(); expect(adjustResource).toHaveBeenCalledTimes(2);
  });
});
