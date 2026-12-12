import { Component, input, output } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { EffectEntry, EffectDefinition } from '../effect-editor.model';
@Component({selector:'app-effect-general',standalone:true,imports:[FormsModule],templateUrl:'./general.html',styleUrl:'./tabs.scss'})
export class EffectGeneral {
 readonly entry=input.required<EffectEntry>(); readonly editable=input(false); readonly definitionChange=output<Partial<EffectDefinition>>(); readonly enabledChange=output<boolean>();
 private rawDescription = '';
 private emittedDescription: string | null = null;
 descriptionValue(): string {
   const stored = (this.entry().definition.informationalBenefits ?? []).join('\n\n');
   return stored === this.emittedDescription ? this.rawDescription : stored;
 }
 description(text:string){
   const paragraphs = text.trim() ? [text] : [];
   this.rawDescription = text; this.emittedDescription = paragraphs.join('\n\n');
   this.definitionChange.emit({informationalBenefits:paragraphs});
 }
 descriptionLength(): number { return (this.entry().definition.informationalBenefits ?? []).reduce((n,t)=>n+Array.from(t).length,0); }
}
