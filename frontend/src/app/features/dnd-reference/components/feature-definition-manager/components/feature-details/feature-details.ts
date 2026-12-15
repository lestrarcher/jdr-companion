import { FeatureChoiceIcons } from "../feature-choice-icons/feature-choice-icons";
import { Component, input, inject } from '@angular/core';
import { FormsModule, ControlContainer } from '@angular/forms';
import type { FeatureDefinitionManager } from '../../feature-definition-manager';
import { ReferencePicker } from '../../../reference-picker/reference-picker';
import { ReferenceIconPicker } from '../../../../../../shared/components/reference-icon-picker/reference-icon-picker';

type EditorContext = Pick<FeatureDefinitionManager, 'activationLabel' | 'activationTypes' | 'form' | 'generateSlug' | 'readOnly' | 'resources' | 'selectedFeature' | 'selectedFeatureId'>;

@Component({
  selector: 'app-feature-details',
  standalone: true,
  imports: [FormsModule, ReferencePicker, ReferenceIconPicker, FeatureChoiceIcons],
  viewProviders: [{ provide: ControlContainer, useFactory: () => inject(ControlContainer, { skipSelf: true }) }],
  templateUrl: './feature-details.html',
  styleUrl: './feature-details.scss',
})
export class FeatureDetails {
  readonly editor = input.required<EditorContext>();
  protected get activationLabel() { return this.editor().activationLabel.bind(this.editor()); }
  protected get activationTypes() { return this.editor().activationTypes; }
  protected get form() { return this.editor().form; }
  protected set form(value: EditorContext['form']) { this.editor().form = value; }
  protected get generateSlug() { return this.editor().generateSlug.bind(this.editor()); }
  protected get readOnly() { return this.editor().readOnly; }
  protected get resources() { return this.editor().resources; }
  protected get selectedFeature() { return this.editor().selectedFeature; }
  protected get selectedFeatureId() { return this.editor().selectedFeatureId; }
}
