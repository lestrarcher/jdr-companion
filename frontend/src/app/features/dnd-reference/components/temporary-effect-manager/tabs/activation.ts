import { Component, input, output } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { EffectEntry, EffectDefinition } from '../effect-editor.model';
@Component({selector:'app-effect-activation',standalone:true,imports:[FormsModule],templateUrl:'./activation.html',styleUrl:'./tabs.scss'})
export class EffectActivation { readonly entry=input.required<EffectEntry>(); readonly editable=input(false); readonly definitionChange=output<Partial<EffectDefinition>>(); readonly enabledChange=output<boolean>();  }
