import { Component, input, output } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { EffectEntry, EffectDefinition } from '../effect-editor.model';
@Component({selector:'app-effect-conditions',standalone:true,imports:[FormsModule],templateUrl:'./conditions.html',styleUrl:'./tabs.scss'})
export class EffectConditions { readonly entry=input.required<EffectEntry>(); readonly editable=input(false); readonly definitionChange=output<Partial<EffectDefinition>>(); readonly enabledChange=output<boolean>(); readonly options=[{key:'no-armor',label:'Sans armure'},{key:'no-medium-heavy-armor',label:'Sans armure intermédiaire ou lourde'},{key:'no-shield',label:'Sans bouclier'}];
 toggle(key:string,on:boolean){let values=this.entry().definition.equipmentConditions.filter(v=>v!==key); if(on){if(key==='no-armor')values=values.filter(v=>v!=='no-medium-heavy-armor');if(key==='no-medium-heavy-armor')values=values.filter(v=>v!=='no-armor');values.push(key);}this.definitionChange.emit({equipmentConditions:values});} }
