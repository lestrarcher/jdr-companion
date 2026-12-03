import { Component, input } from '@angular/core';
import { FormsModule } from '@angular/forms';
import type { FeatureDefinitionManager } from '../../feature-definition-manager';

type EditorContext = Pick<FeatureDefinitionManager, 'assignFeatureToCharacter' | 'assignmentBusy' | 'assignmentCampaignId' | 'assignmentCampaigns' | 'assignmentCharacterId' | 'assignmentCharacters' | 'assignmentMessage' | 'featureAssignments' | 'loadAssignmentCharacters' | 'removeFeatureFromCharacter' | 'selectedFeatureId'>;

@Component({
  selector: 'app-feature-direct-assignments',
  standalone: true,
  imports: [FormsModule],
  templateUrl: './feature-direct-assignments.html',
  styleUrl: './feature-direct-assignments.scss',
})
export class FeatureDirectAssignments {
  readonly editor = input.required<EditorContext>();
  protected get assignFeatureToCharacter() { return this.editor().assignFeatureToCharacter.bind(this.editor()); }
  protected get assignmentBusy() { return this.editor().assignmentBusy; }
  protected get assignmentCampaignId() { return this.editor().assignmentCampaignId; }
  protected set assignmentCampaignId(value: EditorContext['assignmentCampaignId']) { this.editor().assignmentCampaignId = value; }
  protected get assignmentCampaigns() { return this.editor().assignmentCampaigns; }
  protected get assignmentCharacterId() { return this.editor().assignmentCharacterId; }
  protected set assignmentCharacterId(value: EditorContext['assignmentCharacterId']) { this.editor().assignmentCharacterId = value; }
  protected get assignmentCharacters() { return this.editor().assignmentCharacters; }
  protected get assignmentMessage() { return this.editor().assignmentMessage; }
  protected get featureAssignments() { return this.editor().featureAssignments; }
  protected get loadAssignmentCharacters() { return this.editor().loadAssignmentCharacters.bind(this.editor()); }
  protected get removeFeatureFromCharacter() { return this.editor().removeFeatureFromCharacter.bind(this.editor()); }
  protected get selectedFeatureId() { return this.editor().selectedFeatureId; }
}
