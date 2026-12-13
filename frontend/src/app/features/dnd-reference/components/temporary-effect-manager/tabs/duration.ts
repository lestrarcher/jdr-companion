import { Component, input, output } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { EffectEntry, EffectDefinition } from '../effect-editor.model';
@Component({selector:'app-effect-duration',standalone:true,imports:[FormsModule],templateUrl:'./duration.html',styleUrl:'./tabs.scss'})
export class EffectDuration { readonly entry=input.required<EffectEntry>(); readonly editable=input(false); readonly definitionChange=output<Partial<EffectDefinition>>(); readonly enabledChange=output<boolean>(); manual(value:string){this.definitionChange.emit({manualEndConditions:value.split('\n')});} }
