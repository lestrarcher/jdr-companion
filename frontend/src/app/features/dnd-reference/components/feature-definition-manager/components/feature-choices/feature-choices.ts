import { Component, input } from '@angular/core';
import { FormsModule } from '@angular/forms';
import type { FeatureDefinitionManager } from '../../feature-definition-manager';

type EditorContext = Pick<FeatureDefinitionManager, 'activationTypes' | 'addChoiceOption' | 'changeChoiceRule' | 'choiceAddId' | 'choiceBusy' | 'choiceCount' | 'choiceError' | 'choiceName' | 'choiceOptionIds' | 'choiceOptionName' | 'choiceReplacement' | 'choiceRuleId' | 'choiceRules' | 'choiceSuccess' | 'choiceUniqueness' | 'choicesOpened' | 'contextReadOnly' | 'createChoiceOption' | 'creatingChoiceOption' | 'features' | 'form' | 'newChoiceActivation' | 'newChoiceDescription' | 'newChoiceName' | 'removeChoiceOption' | 'saveChoices' | 'selectedFeatureId'>;

@Component({
  selector: 'app-feature-choices',
  standalone: true,
  imports: [FormsModule],
  templateUrl: './feature-choices.html',
  styleUrl: './feature-choices.scss',
})
export class FeatureChoices {
  readonly editor = input.required<EditorContext>();
  protected get activationTypes() { return this.editor().activationTypes; }
  protected get addChoiceOption() { return this.editor().addChoiceOption.bind(this.editor()); }
  protected get changeChoiceRule() { return this.editor().changeChoiceRule.bind(this.editor()); }
  protected get choiceAddId() { return this.editor().choiceAddId; }
  protected set choiceAddId(value: EditorContext['choiceAddId']) { this.editor().choiceAddId = value; }
  protected get choiceBusy() { return this.editor().choiceBusy; }
  protected get choiceCount() { return this.editor().choiceCount; }
  protected set choiceCount(value: EditorContext['choiceCount']) { this.editor().choiceCount = value; }
  protected get choiceError() { return this.editor().choiceError; }
  protected get choiceName() { return this.editor().choiceName; }
  protected set choiceName(value: EditorContext['choiceName']) { this.editor().choiceName = value; }
  protected get choiceOptionIds() { return this.editor().choiceOptionIds; }
  protected set choiceOptionIds(value: EditorContext['choiceOptionIds']) { this.editor().choiceOptionIds = value; }
  protected get choiceOptionName() { return this.editor().choiceOptionName.bind(this.editor()); }
  protected get choiceReplacement() { return this.editor().choiceReplacement; }
  protected set choiceReplacement(value: EditorContext['choiceReplacement']) { this.editor().choiceReplacement = value; }
  protected get choiceRuleId() { return this.editor().choiceRuleId; }
  protected set choiceRuleId(value: EditorContext['choiceRuleId']) { this.editor().choiceRuleId = value; }
  protected get choiceRules() { return this.editor().choiceRules; }
  protected get choiceSuccess() { return this.editor().choiceSuccess; }
  protected get choiceUniqueness() { return this.editor().choiceUniqueness; }
  protected set choiceUniqueness(value: EditorContext['choiceUniqueness']) { this.editor().choiceUniqueness = value; }
  protected get choicesOpened() { return this.editor().choicesOpened; }
  protected get contextReadOnly() { return this.editor().contextReadOnly; }
  protected get createChoiceOption() { return this.editor().createChoiceOption.bind(this.editor()); }
  protected get creatingChoiceOption() { return this.editor().creatingChoiceOption; }
  protected get features() { return this.editor().features; }
  protected get form() { return this.editor().form; }
  protected set form(value: EditorContext['form']) { this.editor().form = value; }
  protected get newChoiceActivation() { return this.editor().newChoiceActivation; }
  protected set newChoiceActivation(value: EditorContext['newChoiceActivation']) { this.editor().newChoiceActivation = value; }
  protected get newChoiceDescription() { return this.editor().newChoiceDescription; }
  protected set newChoiceDescription(value: EditorContext['newChoiceDescription']) { this.editor().newChoiceDescription = value; }
  protected get newChoiceName() { return this.editor().newChoiceName; }
  protected set newChoiceName(value: EditorContext['newChoiceName']) { this.editor().newChoiceName = value; }
  protected get removeChoiceOption() { return this.editor().removeChoiceOption.bind(this.editor()); }
  protected get saveChoices() { return this.editor().saveChoices.bind(this.editor()); }
  protected get selectedFeatureId() { return this.editor().selectedFeatureId; }
}
