# Connecting Claude to Neos – a guide for editors

With the AI assistant you work on your website's content from Claude. You ask, for example, "Write a news item about the opening of our new branch" or "Check the texts on the contact page for spelling mistakes", and Claude does the work in Neos.

You don't need to worry that anything goes live unnoticed:

- Claude works with **your own Neos account**. What you may not change in Neos, Claude cannot change either.
- All changes go to **your own AI workspace** first. You review them there before they appear on the website.
- Claude only publishes when **you explicitly ask for it**.

## What do you need?

- **A Neos account with access to the AI assistant.** Your administrator turns this on for you. In Neos you then see **AI assistant** under **Management**. If you don't see it, ask your administrator for access.
- **A Claude account.** You can connect from claude.ai in the browser, from the Claude Desktop app or from Claude Code.
- **Do you use a Claude Team or Enterprise account?** Then an Owner of your Claude organization has to add the connector for the organization first. After that everyone connects it with their own Neos account.

## Step 1: find the connector URL

1. Log in to Neos.
2. Go to **Management → AI assistant**.
3. Copy the **Connector URL** with the **Copy** button. The URL ends in `/neos/mcp/server`.

The same page also describes the steps below in short.

![The AI assistant module in Neos, with the connector URL and your connections](images/editor-guide/en/module.png)

## Step 2: connect

### In claude.ai or Claude Desktop

1. Open Claude and go to **Plugins** in the sidebar. If you don't see it, look under **Customize → Connectors**: Claude renames its menus from time to time.
2. Click **Add** in the top right and choose **Add custom connector**.

   ![In Claude under Plugins: the Add menu with "Add custom connector"](images/editor-guide/claude-add-menu.png)

3. Give the connector a recognisable name, for instance the name of your website, and paste the connector URL.

   ![The "Add custom connector" window with a name and the connector URL](images/editor-guide/claude-add-dialog.png)

4. Click **Continue**. If you then see a **Connect** button, click it.
5. A page of your own website opens. Log in with your Neos account if asked.

   ![The Neos login page](images/editor-guide/en/login.jpg)

6. You see the question **Connect the AI assistant**: Claude wants to work on the website on your behalf. Choose **Allow**.

   ![The question "Connect the AI assistant" with the buttons Deny and Allow](images/editor-guide/en/consent.png)

You are back in Claude and the connector is on. You can now ask for help with your website in a chat.

### In Claude Code

1. Run this command in a terminal. Replace `<name>` by a name of your choice and `<connector-url>` by the URL from step 1:

   ```
   claude mcp add --transport http <name> <connector-url>
   ```

2. Start Claude Code and type `/mcp`.
3. Select the connector. The Neos login page opens in your browser; log in and choose **Allow**.

## Working with Claude

Ask in plain language for what you want. A few examples:

- "Which pages are there under News?"
- "Create a page 'Open day 14 March' under News with a short introduction and a text block about the programme."
- "Rewrite the introduction on the homepage so it is shorter and friendlier."
- "Prepare the German translation of the About us page."
- "Upload this photo and add it to the item about the open day."
- "What have you changed so far?"

Tips:

- **Be specific.** Name the page, the place on the page and what should change.
- **Ask for an overview** of the changes before you start reviewing.
- Claude may ask you to confirm before it does something in Neos. In the connector's settings in Claude you decide which actions are always allowed and for which Claude asks first.

### Several websites

- **One Neos with several websites:** you need one connector. Tell Claude which website you want to work on, for instance "Work on the web shop's website". Claude can also show you which websites there are.
- **Several separate Neos installations:** each installation has its own connector URL. Connect each one separately, each with its own name, so that you and Claude can tell them apart. You log in to each website with the account of that website.

## Step 3: review and publish the changes

Everything Claude changes is in your **AI workspace**. That workspace is called *AI – your name*. Only you can open it.

1. In Neos, go to **Management → Workspaces**.
2. At **AI – your name**, click **Review**.
3. Look at what changed in each change.
4. **Publish** what is right and **discard** what is not.

This is what it looks like in Neos 9:

![The list of workspaces in Neos 9, with the Review button at "AI – Rita Redacteur"](images/editor-guide/en/workspaces-neos9.png)

![The review of the AI workspace in Neos 9: the old and the new value of each change](images/editor-guide/en/review-neos9.png)

<details>
<summary>This is what it looks like in Neos 8</summary>

![The list of workspaces in Neos 8, with the Review button at "AI – Rita Redacteur"](images/editor-guide/en/workspaces-neos8.png)

![The review of the AI workspace in Neos 8](images/editor-guide/en/review-neos8.png)

</details>

You can also ask Claude to publish, for instance "Publish the changes on the Open day page". Claude only does that when you ask for it yourself. To publish, you also need the right to publish to live in Neos yourself.

Important:

- **Do not select the AI workspace as your own workspace** in the Neos content module. What you publish yourself then goes into the AI workspace instead of onto the website.
- **Did colleagues change the same page in the meantime?** Whoever publishes last wins. So review before you publish. If publishing fails because the changes conflict with what is already live, ask Claude to update the workspace (Neos 9 only). Claude first shows which changes conflict and only discards something when you ask for it.

## What Claude does and does not do

- Claude can read, create, change, move and delete pages and content, prepare translations and upload images, as far as your rights in Neos allow.
- **Images and files that Claude uploads are in the Media module right away.** They do not go through your AI workspace: colleagues see them at once, and anyone with the link can open the file, even before the page is published. So don't let Claude upload confidential files.
- Claude does not give preview links of unpublished pages. Review the changes in Neos.
- What is deleted stays in your AI workspace until you publish. Discard the deletion if it was a mistake.

## Managing your connections

Under **Management → AI assistant**, **Your connections** shows which Claude apps you are connected with, since when, and when they were last used.

- Choose **Revoke** to end a connection. Claude then no longer has access to Neos. To continue later, connect again from Claude.
- If you don't use the connection for a while (30 days by default), Claude asks you to log in to Neos again.
- If your administrator takes away your access to the AI assistant, the connection stops working at once.

Administrators see everyone's connections under **All connections** and can revoke them.

## Troubleshooting

| What you see | What you can do |
|---|---|
| You don't see **AI assistant** under Management, or you get **No access** | Your account does not have access yet. Ask your administrator to give you the role for the AI assistant. |
| **Editor access is not enabled on this site** or **not completely configured** | The AI assistant is not (yet) turned on for this website. Contact your administrator. |
| **Temporarily unavailable** while connecting | Something is wrong with the website's settings. Ask your administrator to run the check `./flow mcp:checkEditorAccess`. |
| **Invalid request** | Connecting took too long or the link was already used. Start connecting again from Claude. |
| Claude says it may not change a page | Your own rights in Neos don't allow it. Ask your administrator if you think that is wrong. |
| Claude says the AI workspace cannot be used or the database needs an update | Contact your administrator and pass on Claude's message. |
| Connecting fails and you never reach the Neos login page | A security service of the website (such as Cloudflare) may be blocking Claude. Contact your administrator. |
| You don't see the changes on the website | They are still in your AI workspace. Review and publish them (step 3). |
