{!! '<'.'?xml version="1.0" encoding="UTF-8"?>' !!}
<!-- Audira Reader add-in-only manifest (ADR-052, ADR-057), generated from APP_URL for this deployment. -->
<OfficeApp xmlns="http://schemas.microsoft.com/office/appforoffice/1.1" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:bt="http://schemas.microsoft.com/office/officeappbasictypes/1.0" xmlns:ov="http://schemas.microsoft.com/office/taskpaneappversionoverrides" xsi:type="TaskPaneApp">
  <Id>{{ $id }}</Id>
  <Version>{{ $version }}</Version>
  <ProviderName>AUDIRA</ProviderName>
  <DefaultLocale>en-US</DefaultLocale>
  <DisplayName DefaultValue="Audira Reader"/>
  <Description DefaultValue="Open, edit and sign off AUDIRA audit working papers in Excel."/>
  <IconUrl DefaultValue="{{ $base }}/reader/icons/icon-32.png"/>
  <HighResolutionIconUrl DefaultValue="{{ $base }}/reader/icons/icon-64.png"/>
  <SupportUrl DefaultValue="{{ $base }}/reader/install"/>
  <AppDomains>
    <AppDomain>{{ $base }}</AppDomain>
  </AppDomains>
  <Hosts>
    <Host Name="Workbook"/>
  </Hosts>
  <Requirements>
    <Sets DefaultMinVersion="1.1">
      <Set Name="ExcelApi" MinVersion="1.8"/>
    </Sets>
  </Requirements>
  <DefaultSettings>
    <SourceLocation DefaultValue="{{ $base }}/reader/taskpane"/>
  </DefaultSettings>
  <Permissions>ReadWriteDocument</Permissions>
  <!-- V1_0: older Excel (no shared runtime) gets one "Audira Reader" button on the Home tab. -->
  <VersionOverrides xmlns="http://schemas.microsoft.com/office/taskpaneappversionoverrides" xsi:type="VersionOverridesV1_0">
    <Hosts>
      <Host xsi:type="Workbook">
        <DesktopFormFactor>
          <GetStarted>
            <Title resid="Audira.GetStarted.Title"/>
            <Description resid="Audira.GetStarted.Description"/>
            <LearnMoreUrl resid="Audira.Install.Url"/>
          </GetStarted>
          <ExtensionPoint xsi:type="PrimaryCommandSurface">
            <OfficeTab id="TabHome">
              <Group id="Audira.Group">
                <Label resid="Audira.Group.Label"/>
                <Icon>
                  <bt:Image size="16" resid="Audira.Icon.16"/>
                  <bt:Image size="32" resid="Audira.Icon.32"/>
                  <bt:Image size="80" resid="Audira.Icon.80"/>
                </Icon>
                <Control xsi:type="Button" id="Audira.OpenPane">
                  <Label resid="Audira.Button.Label"/>
                  <Supertip>
                    <Title resid="Audira.Button.Label"/>
                    <Description resid="Audira.Button.Tooltip"/>
                  </Supertip>
                  <Icon>
                    <bt:Image size="16" resid="Audira.Icon.16"/>
                    <bt:Image size="32" resid="Audira.Icon.32"/>
                    <bt:Image size="80" resid="Audira.Icon.80"/>
                  </Icon>
                  <Action xsi:type="ShowTaskpane">
                    <TaskpaneId>AudiraReader</TaskpaneId>
                    <SourceLocation resid="Audira.Taskpane.Url"/>
                  </Action>
                </Control>
              </Group>
            </OfficeTab>
          </ExtensionPoint>
        </DesktopFormFactor>
      </Host>
    </Hosts>
    <Resources>
      <bt:Images>
        <bt:Image id="Audira.Icon.16" DefaultValue="{{ $base }}/reader/icons/icon-16.png"/>
        <bt:Image id="Audira.Icon.32" DefaultValue="{{ $base }}/reader/icons/icon-32.png"/>
        <bt:Image id="Audira.Icon.80" DefaultValue="{{ $base }}/reader/icons/icon-80.png"/>
      </bt:Images>
      <bt:Urls>
        <bt:Url id="Audira.Taskpane.Url" DefaultValue="{{ $base }}/reader/taskpane"/>
        <bt:Url id="Audira.Install.Url" DefaultValue="{{ $base }}/reader/install"/>
      </bt:Urls>
      <bt:ShortStrings>
        <bt:String id="Audira.Group.Label" DefaultValue="AUDIRA"/>
        <bt:String id="Audira.Button.Label" DefaultValue="Audira Reader"/>
        <bt:String id="Audira.GetStarted.Title" DefaultValue="Audira Reader is ready"/>
      </bt:ShortStrings>
      <bt:LongStrings>
        <bt:String id="Audira.Button.Tooltip" DefaultValue="Open AUDIRA working papers, save new versions and sign off without leaving Excel."/>
        <bt:String id="Audira.GetStarted.Description" DefaultValue="Use the AUDIRA tab, or Audira Reader on the Home tab, and sign in with your AUDIRA account."/>
      </bt:LongStrings>
    </Resources>
    <!-- V1_1: Excel with a shared runtime gets the AUDIRA tab; its buttons run in the task-pane page. -->
    <VersionOverrides xmlns="http://schemas.microsoft.com/office/taskpaneappversionoverrides/1.1" xsi:type="VersionOverridesV1_1">
      <Requirements>
        <bt:Sets DefaultMinVersion="1.1">
          <bt:Set Name="SharedRuntime" MinVersion="1.1"/>
        </bt:Sets>
      </Requirements>
      <Hosts>
        <Host xsi:type="Workbook">
          <Runtimes>
            <Runtime resid="Audira.Taskpane.Url" lifetime="long"/>
          </Runtimes>
          <DesktopFormFactor>
            <GetStarted>
              <Title resid="Audira.GetStarted.Title"/>
              <Description resid="Audira.GetStarted.Description"/>
              <LearnMoreUrl resid="Audira.Install.Url"/>
            </GetStarted>
            <FunctionFile resid="Audira.Taskpane.Url"/>
            <ExtensionPoint xsi:type="PrimaryCommandSurface">
              <CustomTab id="Audira.Tab">
                <Group id="Audira.Signoff">
                  <Label resid="Audira.Signoff.Label"/>
                  <Icon>
                    <bt:Image size="16" resid="Icon.prepared.16"/>
                    <bt:Image size="32" resid="Icon.prepared.32"/>
                    <bt:Image size="80" resid="Icon.prepared.80"/>
                  </Icon>
                  <Control xsi:type="Button" id="Audira.Prepared">
                    <Label resid="Audira.Prepared.Label"/>
                    <Supertip>
                      <Title resid="Audira.Prepared.Label"/>
                      <Description resid="Audira.Prepared.Tip"/>
                    </Supertip>
                    <Icon>
                      <bt:Image size="16" resid="Icon.prepared.16"/>
                      <bt:Image size="32" resid="Icon.prepared.32"/>
                      <bt:Image size="80" resid="Icon.prepared.80"/>
                    </Icon>
                    <Action xsi:type="ExecuteFunction">
                      <FunctionName>markPrepared</FunctionName>
                    </Action>
                  </Control>
                  <Control xsi:type="Button" id="Audira.Reviewed">
                    <Label resid="Audira.Reviewed.Label"/>
                    <Supertip>
                      <Title resid="Audira.Reviewed.Label"/>
                      <Description resid="Audira.Reviewed.Tip"/>
                    </Supertip>
                    <Icon>
                      <bt:Image size="16" resid="Icon.reviewed.16"/>
                      <bt:Image size="32" resid="Icon.reviewed.32"/>
                      <bt:Image size="80" resid="Icon.reviewed.80"/>
                    </Icon>
                    <Action xsi:type="ExecuteFunction">
                      <FunctionName>markReviewed</FunctionName>
                    </Action>
                  </Control>
                  <Control xsi:type="Button" id="Audira.Final">
                    <Label resid="Audira.Final.Label"/>
                    <Supertip>
                      <Title resid="Audira.Final.Label"/>
                      <Description resid="Audira.Final.Tip"/>
                    </Supertip>
                    <Icon>
                      <bt:Image size="16" resid="Icon.final.16"/>
                      <bt:Image size="32" resid="Icon.final.32"/>
                      <bt:Image size="80" resid="Icon.final.80"/>
                    </Icon>
                    <Action xsi:type="ExecuteFunction">
                      <FunctionName>markFinalReviewed</FunctionName>
                    </Action>
                  </Control>
                  <Control xsi:type="Button" id="Audira.Return">
                    <Label resid="Audira.Return.Label"/>
                    <Supertip>
                      <Title resid="Audira.Return.Label"/>
                      <Description resid="Audira.Return.Tip"/>
                    </Supertip>
                    <Icon>
                      <bt:Image size="16" resid="Icon.return.16"/>
                      <bt:Image size="32" resid="Icon.return.32"/>
                      <bt:Image size="80" resid="Icon.return.80"/>
                    </Icon>
                    <Action xsi:type="ExecuteFunction">
                      <FunctionName>returnToPreparer</FunctionName>
                    </Action>
                  </Control>
                </Group>
                <Group id="Audira.Notes">
                  <Label resid="Audira.Notes.Label"/>
                  <Icon>
                    <bt:Image size="16" resid="Icon.note.16"/>
                    <bt:Image size="32" resid="Icon.note.32"/>
                    <bt:Image size="80" resid="Icon.note.80"/>
                  </Icon>
                  <Control xsi:type="Button" id="Audira.ReviewNote">
                    <Label resid="Audira.ReviewNote.Label"/>
                    <Supertip>
                      <Title resid="Audira.ReviewNote.Label"/>
                      <Description resid="Audira.ReviewNote.Tip"/>
                    </Supertip>
                    <Icon>
                      <bt:Image size="16" resid="Icon.note.16"/>
                      <bt:Image size="32" resid="Icon.note.32"/>
                      <bt:Image size="80" resid="Icon.note.80"/>
                    </Icon>
                    <Action xsi:type="ExecuteFunction">
                      <FunctionName>reviewNote</FunctionName>
                    </Action>
                  </Control>
                  <Control xsi:type="Button" id="Audira.Coaching">
                    <Label resid="Audira.Coaching.Label"/>
                    <Supertip>
                      <Title resid="Audira.Coaching.Label"/>
                      <Description resid="Audira.Coaching.Tip"/>
                    </Supertip>
                    <Icon>
                      <bt:Image size="16" resid="Icon.coach.16"/>
                      <bt:Image size="32" resid="Icon.coach.32"/>
                      <bt:Image size="80" resid="Icon.coach.80"/>
                    </Icon>
                    <Action xsi:type="ExecuteFunction">
                      <FunctionName>coachingNote</FunctionName>
                    </Action>
                  </Control>
                </Group>
                <Group id="Audira.Workbook">
                  <Label resid="Audira.Workbook.Label"/>
                  <Icon>
                    <bt:Image size="16" resid="Icon.save.16"/>
                    <bt:Image size="32" resid="Icon.save.32"/>
                    <bt:Image size="80" resid="Icon.save.80"/>
                  </Icon>
                  <Control xsi:type="Button" id="Audira.Save">
                    <Label resid="Audira.Save.Label"/>
                    <Supertip>
                      <Title resid="Audira.Save.Label"/>
                      <Description resid="Audira.Save.Tip"/>
                    </Supertip>
                    <Icon>
                      <bt:Image size="16" resid="Icon.save.16"/>
                      <bt:Image size="32" resid="Icon.save.32"/>
                      <bt:Image size="80" resid="Icon.save.80"/>
                    </Icon>
                    <Action xsi:type="ExecuteFunction">
                      <FunctionName>saveToAudira</FunctionName>
                    </Action>
                  </Control>
                  <Control xsi:type="Button" id="Audira.Release">
                    <Label resid="Audira.Release.Label"/>
                    <Supertip>
                      <Title resid="Audira.Release.Label"/>
                      <Description resid="Audira.Release.Tip"/>
                    </Supertip>
                    <Icon>
                      <bt:Image size="16" resid="Icon.unlock.16"/>
                      <bt:Image size="32" resid="Icon.unlock.32"/>
                      <bt:Image size="80" resid="Icon.unlock.80"/>
                    </Icon>
                    <Action xsi:type="ExecuteFunction">
                      <FunctionName>releaseLock</FunctionName>
                    </Action>
                  </Control>
                </Group>
                <Group id="Audira.App">
                  <Label resid="Audira.App.Label"/>
                  <Icon>
                    <bt:Image size="16" resid="Icon.panel.16"/>
                    <bt:Image size="32" resid="Icon.panel.32"/>
                    <bt:Image size="80" resid="Icon.panel.80"/>
                  </Icon>
                  <Control xsi:type="Button" id="Audira.Panel">
                    <Label resid="Audira.Panel.Label"/>
                    <Supertip>
                      <Title resid="Audira.Panel.Label"/>
                      <Description resid="Audira.Panel.Tip"/>
                    </Supertip>
                    <Icon>
                      <bt:Image size="16" resid="Icon.panel.16"/>
                      <bt:Image size="32" resid="Icon.panel.32"/>
                      <bt:Image size="80" resid="Icon.panel.80"/>
                    </Icon>
                    <Action xsi:type="ShowTaskpane">
                      <TaskpaneId>AudiraReader</TaskpaneId>
                      <SourceLocation resid="Audira.Taskpane.Url"/>
                    </Action>
                  </Control>
                  <Control xsi:type="Button" id="Audira.Account">
                    <Label resid="Audira.Account.Label"/>
                    <Supertip>
                      <Title resid="Audira.Account.Label"/>
                      <Description resid="Audira.Account.Tip"/>
                    </Supertip>
                    <Icon>
                      <bt:Image size="16" resid="Icon.account.16"/>
                      <bt:Image size="32" resid="Icon.account.32"/>
                      <bt:Image size="80" resid="Icon.account.80"/>
                    </Icon>
                    <Action xsi:type="ExecuteFunction">
                      <FunctionName>account</FunctionName>
                    </Action>
                  </Control>
                </Group>
                <Label resid="Audira.Tab.Label"/>
              </CustomTab>
            </ExtensionPoint>
          </DesktopFormFactor>
        </Host>
      </Hosts>
      <Resources>
        <bt:Images>
          <bt:Image id="Audira.Icon.16" DefaultValue="{{ $base }}/reader/icons/icon-16.png"/>
          <bt:Image id="Audira.Icon.32" DefaultValue="{{ $base }}/reader/icons/icon-32.png"/>
          <bt:Image id="Audira.Icon.80" DefaultValue="{{ $base }}/reader/icons/icon-80.png"/>
          <bt:Image id="Icon.account.16" DefaultValue="{{ $base }}/reader/icons/account-16.png"/>
          <bt:Image id="Icon.account.32" DefaultValue="{{ $base }}/reader/icons/account-32.png"/>
          <bt:Image id="Icon.account.80" DefaultValue="{{ $base }}/reader/icons/account-80.png"/>
          <bt:Image id="Icon.coach.16" DefaultValue="{{ $base }}/reader/icons/coach-16.png"/>
          <bt:Image id="Icon.coach.32" DefaultValue="{{ $base }}/reader/icons/coach-32.png"/>
          <bt:Image id="Icon.coach.80" DefaultValue="{{ $base }}/reader/icons/coach-80.png"/>
          <bt:Image id="Icon.final.16" DefaultValue="{{ $base }}/reader/icons/final-16.png"/>
          <bt:Image id="Icon.final.32" DefaultValue="{{ $base }}/reader/icons/final-32.png"/>
          <bt:Image id="Icon.final.80" DefaultValue="{{ $base }}/reader/icons/final-80.png"/>
          <bt:Image id="Icon.note.16" DefaultValue="{{ $base }}/reader/icons/note-16.png"/>
          <bt:Image id="Icon.note.32" DefaultValue="{{ $base }}/reader/icons/note-32.png"/>
          <bt:Image id="Icon.note.80" DefaultValue="{{ $base }}/reader/icons/note-80.png"/>
          <bt:Image id="Icon.panel.16" DefaultValue="{{ $base }}/reader/icons/panel-16.png"/>
          <bt:Image id="Icon.panel.32" DefaultValue="{{ $base }}/reader/icons/panel-32.png"/>
          <bt:Image id="Icon.panel.80" DefaultValue="{{ $base }}/reader/icons/panel-80.png"/>
          <bt:Image id="Icon.prepared.16" DefaultValue="{{ $base }}/reader/icons/prepared-16.png"/>
          <bt:Image id="Icon.prepared.32" DefaultValue="{{ $base }}/reader/icons/prepared-32.png"/>
          <bt:Image id="Icon.prepared.80" DefaultValue="{{ $base }}/reader/icons/prepared-80.png"/>
          <bt:Image id="Icon.return.16" DefaultValue="{{ $base }}/reader/icons/return-16.png"/>
          <bt:Image id="Icon.return.32" DefaultValue="{{ $base }}/reader/icons/return-32.png"/>
          <bt:Image id="Icon.return.80" DefaultValue="{{ $base }}/reader/icons/return-80.png"/>
          <bt:Image id="Icon.reviewed.16" DefaultValue="{{ $base }}/reader/icons/reviewed-16.png"/>
          <bt:Image id="Icon.reviewed.32" DefaultValue="{{ $base }}/reader/icons/reviewed-32.png"/>
          <bt:Image id="Icon.reviewed.80" DefaultValue="{{ $base }}/reader/icons/reviewed-80.png"/>
          <bt:Image id="Icon.save.16" DefaultValue="{{ $base }}/reader/icons/save-16.png"/>
          <bt:Image id="Icon.save.32" DefaultValue="{{ $base }}/reader/icons/save-32.png"/>
          <bt:Image id="Icon.save.80" DefaultValue="{{ $base }}/reader/icons/save-80.png"/>
          <bt:Image id="Icon.unlock.16" DefaultValue="{{ $base }}/reader/icons/unlock-16.png"/>
          <bt:Image id="Icon.unlock.32" DefaultValue="{{ $base }}/reader/icons/unlock-32.png"/>
          <bt:Image id="Icon.unlock.80" DefaultValue="{{ $base }}/reader/icons/unlock-80.png"/>
        </bt:Images>
        <bt:Urls>
          <bt:Url id="Audira.Taskpane.Url" DefaultValue="{{ $base }}/reader/taskpane"/>
          <bt:Url id="Audira.Install.Url" DefaultValue="{{ $base }}/reader/install"/>
        </bt:Urls>
        <bt:ShortStrings>
          <bt:String id="Audira.Group.Label" DefaultValue="AUDIRA"/>
          <bt:String id="Audira.Button.Label" DefaultValue="Audira Reader"/>
          <bt:String id="Audira.GetStarted.Title" DefaultValue="Audira Reader is ready"/>
          <bt:String id="Audira.Tab.Label" DefaultValue="AUDIRA"/>
          <bt:String id="Audira.Signoff.Label" DefaultValue="Sign-off"/>
          <bt:String id="Audira.Prepared.Label" DefaultValue="Mark prepared"/>
          <bt:String id="Audira.Reviewed.Label" DefaultValue="Mark reviewed"/>
          <bt:String id="Audira.Final.Label" DefaultValue="Final review"/>
          <bt:String id="Audira.Return.Label" DefaultValue="Return to preparer"/>
          <bt:String id="Audira.Notes.Label" DefaultValue="Notes"/>
          <bt:String id="Audira.ReviewNote.Label" DefaultValue="Review note"/>
          <bt:String id="Audira.Coaching.Label" DefaultValue="Coaching note"/>
          <bt:String id="Audira.Workbook.Label" DefaultValue="Workbook"/>
          <bt:String id="Audira.Save.Label" DefaultValue="Save to AUDIRA"/>
          <bt:String id="Audira.Release.Label" DefaultValue="Release lock"/>
          <bt:String id="Audira.App.Label" DefaultValue="AUDIRA"/>
          <bt:String id="Audira.Panel.Label" DefaultValue="Open panel"/>
          <bt:String id="Audira.Account.Label" DefaultValue="Sign in / out"/>
        </bt:ShortStrings>
        <bt:LongStrings>
          <bt:String id="Audira.Button.Tooltip" DefaultValue="Open AUDIRA working papers, save new versions and sign off without leaving Excel."/>
          <bt:String id="Audira.GetStarted.Description" DefaultValue="Use the AUDIRA tab, or Audira Reader on the Home tab, and sign in with your AUDIRA account."/>
          <bt:String id="Audira.Prepared.Tip" DefaultValue="Sign off the working paper for this workbook as preparer."/>
          <bt:String id="Audira.Reviewed.Tip" DefaultValue="Sign off the working paper for this workbook as reviewer."/>
          <bt:String id="Audira.Final.Tip" DefaultValue="Sign the final review of the working paper for this workbook."/>
          <bt:String id="Audira.Return.Tip" DefaultValue="Send the working paper back to its preparer with a reason. All sign-offs are withdrawn."/>
          <bt:String id="Audira.ReviewNote.Tip" DefaultValue="Raise a review note on the working paper. It must be answered and cleared before sign-off."/>
          <bt:String id="Audira.Coaching.Tip" DefaultValue="Add a coaching note for a team member. Kept in the file; does not block sign-off."/>
          <bt:String id="Audira.Save.Tip" DefaultValue="Upload this workbook to AUDIRA as a new version (scanned for malware)."/>
          <bt:String id="Audira.Release.Tip" DefaultValue="End your edit lock without uploading. Others can then edit the workbook."/>
          <bt:String id="Audira.Panel.Tip" DefaultValue="Show the Audira Reader panel: engagements, working papers and notes."/>
          <bt:String id="Audira.Account.Tip" DefaultValue="Sign in to AUDIRA, or sign out of this Excel session."/>
        </bt:LongStrings>
      </Resources>
    </VersionOverrides>
  </VersionOverrides>
</OfficeApp>
